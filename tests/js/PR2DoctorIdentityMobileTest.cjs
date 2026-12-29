const assert = require('node:assert/strict');
const mobileRender = require('./mobileRender.cjs');

function fragment(html, dir) {
    const styles = ['studio','studio-theme','studio-workspace','studio-controls','studio-forms','studio-calendar'];
    return `<!doctype html><html dir="${dir}"><head><meta charset="utf-8">
        ${styles.map(name=>`<link rel="stylesheet" href="/assets/css/${name}.css">`).join('')}
        </head><body class="studio"><main>${html}</main></body></html>`;
}

mobileRender('PR2DoctorIdentityUiTest', process.env.PR2_BROWSER_BINARY, async (page, open) => {
    for (const surface of ['create','edit']) {
        const ids = (await open(surface)).map(String);
        const select = page.locator('select[name=provider_user_id]').first();
        const options = await select.evaluate(s=>Array.from(s.options,o=>[o.value,o.text.trim()]).filter(([v])=>v));
        assert.deepEqual(options.map(([id])=>id),ids);
        for (const [id,text] of options) assert(text.endsWith(' - #'+id));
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
    for (const surface of ['quick','drawer']) await book(page, open, surface);
    const ids = (await open('calendar',fragment)).map(String);
    const track = page.locator('.doctor-dayboard-track');
    assert(await track.evaluate(e=>e.scrollWidth<=e.clientWidth+1));
    const columns = track.locator('[data-provider-user-id]');
    assert.equal(await columns.count(), ids.length);
    assert(await columns.evaluateAll(nodes=>nodes.every((el,i)=>{
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.left >= -1 && r.right <= innerWidth+1
            && (i === 0 || r.top >= nodes[i-1].getBoundingClientRect().bottom);
    })));
    for (const id of ids) {
        const header = track.locator('[data-provider-user-id="'+id+'"] header');
        assert((await header.locator('h3').innerText()).endsWith(' - #'+id));
        const book = header.locator('a');
        await book.focus();
        assert(await book.evaluate(el=>el === document.activeElement));
        const query = new URL(await book.getAttribute('href')).searchParams;
        assert.equal(query.get('provider_user_id'),id);
        assert.equal(query.get('appointment_date'),'2026-11-09');
    }
}).catch(error=>{console.error(error);process.exitCode=1;});

async function book(page, open, surface) {
    const quick = surface === 'quick';
    const requests = [];
    const inspect = req => {
        const url = new URL(req.url());
        if (req.method() === 'GET' && url.pathname === '/appointment/available-time-slots') requests.push(url.searchParams);
    };
    page.on('request', inspect);
    const {ids, patient, room} = await open(surface);
    const search = '**/api/search/patients*';
    await page.route(search, route => route.fulfill({json:{results:[{id:patient,text:'Synthetic Patient'}]}}));
    const store = '**/appointment/store';
    const posts = [];
    await page.route(store, route => {
        posts.push(route.request());
        return route.fulfill(quick ? {status:204} : {status:200, contentType:'text/html', body:'<p>Submitted</p>'});
    });
    const opener = page.locator(quick ? 'main [data-booking-create-open]:visible' : '.patient-appointment-create-action[data-app-drawer-open="patientAppointmentDrawer"]');
    await opener.press('Enter');
    const panel = page.locator(quick ? '#booking-create-dialog' : '#patientAppointmentDrawer');
    const form = panel.locator(quick ? 'form' : '#patientAppointmentDrawerForm');
    await form.locator(':focus').waitFor();
    const fits = el => el.scrollWidth <= el.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth + 1;
    assert(await panel.evaluate(fits), surface);
    if (quick) {
        const patientSearch = form.locator('#patientSelect-search');
        await patientSearch.press('ArrowDown');
        await page.locator('#patientSelect-options [role=option]').waitFor();
        await patientSearch.press('Home');
        await patientSearch.press('Enter');
    }
    await form.locator('[name=appointment_type]').selectOption('consultation');
    const select = form.locator(quick ? '#providerSelect' : '#contextual_providerSelect');
    const picker = quick ? form.locator('#providerSelect-search') : select;
    const roomSelect = form.locator('select[name=room_id]');
    assert.equal(await roomSelect.inputValue(), '');
    await form.locator('[name=appointment_time] option[value="10:00"]').waitFor({state:'attached'});
    await roomSelect.selectOption(String(room));
    for (const index of [3, 0]) {
        if (quick) await picker.press('ArrowDown');
        await picker.press(index ? 'End' : 'Home');
        if (quick) await picker.press('Enter');
        else if (!index) await picker.press('ArrowDown');
        const id = String(ids[index]);
        assert.equal(await roomSelect.inputValue(), String(room));
        await form.locator('[name=appointment_time] option[value="10:00"]').waitFor({state:'attached'});
        assert.equal(await form.locator('[name=appointment_time] option[value="11:00"]').count(), index ? 0 : 1);
        assert.equal(await select.inputValue(), id);
        assert(await picker.isVisible());
        const label = quick ? await picker.inputValue() : await select.evaluate(el => el.selectedOptions[0].text);
        assert(label.endsWith(' - #'+id) && label.includes('Duplicate Doctor'), label);
        await form.locator('[name=appointment_time]').selectOption('10:00');
    }
    assert(await panel.evaluate(fits));
    const submit = panel.locator(quick ? 'button[type=submit]' : 'button[form=patientAppointmentDrawerForm]');
    assert(await submit.evaluate((button,id) => button.form === document.querySelector(id),quick?'#booking-create-dialog form':'#patientAppointmentDrawerForm'));
    await Promise.all([page.waitForResponse(store),submit.press('Enter')]);
    if (!quick) await page.waitForURL(store);
    assert(requests.length > 0);
    for (const query of requests) {
        assert.deepEqual(query.getAll('partial'), ['1']);
        assert(!query.has('provider_user_id') && !query.has('room_id'));
    }
    page.off('request', inspect);
    await page.unroute(store);
    await page.unroute(search);
    assert.equal(posts.length, 1);
    const [post] = posts;
    assert.equal(post.method(), 'POST');
    const type = post.headers()['content-type'];
    assert.equal(type.split(';')[0], quick ? 'multipart/form-data' : 'application/x-www-form-urlencoded');
    const data = await new Response(post.postDataBuffer(), {headers:{'content-type':type}}).formData();
    for (const [key,value] of Object.entries({provider_user_id:ids[0],patient_id:patient,room_id:room,appointment_time:'10:00'}))
        assert.deepEqual(data.getAll(key), [String(value)]);
}
