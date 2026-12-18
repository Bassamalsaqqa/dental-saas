const assert = require('node:assert/strict');
const mobileRender = require('./mobileRender.cjs');
const binary = process.env.SCHEDULE_IMPACT_BROWSER_BINARY || process.env.PR2_BROWSER_BINARY;

mobileRender('ScheduleImpactUiRenderingTest', binary, async (page, open) => {
    for (const surface of ['preview','recheck']) {
        const data = await open(surface);
        const main = page.locator('main');
        const text = await main.innerText();
        for (const value of [data.hostile_provider,data.before_reason,data.after_reason]) assert(text.includes(value),value);
        assert.equal(await main.locator('[data-xss],img[src="impact-hostile"]').count(),0);
        assert(await main.locator('.impact-table small').filter({hasText:new RegExp('^#'+data.provider_id+'$')}).first().isVisible());
        const review = main.locator('form:has([name=refresh_preview])');
        assert.equal(await review.getAttribute('method'),'post');
        assert.equal(await review.locator('[name=proposed_dto_json]').inputValue(),data.proposal);
        const fields = main.locator('textarea[name^="dispositions["]');
        if (surface === 'recheck') {
            assert(text.includes(data.retain_reason));
            assert.equal(await fields.count(),0);
            assert.equal(await main.locator('#schedule-impact-apply,[name=acknowledged],[name=proof_token],[data-unresolved-impact]').count(),0);
            await review.locator('button[type=submit]').focus();
            continue;
        }
        const ids = data.affected_ids.map(String);
        assert.equal(ids.length,505);
        assert.deepEqual(await fields.evaluateAll(nodes=>nodes.map(el=>el.name)),ids.map(id=>'dispositions['+id+'][reason]'));
        assert.equal(await review.locator('[name^="dispositions["]').count(),1010);
        const reason = id=>'Retain العربية #'+id+' <script>literal</script>';
        await fields.first().fill(reason(ids[0]));
        await fields.last().fill(reason(ids.at(-1)));
        await main.locator('[data-copy-reason]').press('Enter');
        assert.equal(await fields.nth(1).inputValue(),reason(ids[0]));
        assert.equal(await fields.last().inputValue(),reason(ids.at(-1)));
        await fields.evaluateAll((nodes,values)=>nodes.forEach((el,i)=>el.value=values[i]),ids.map(reason));
        const ack = review.locator('[name=acknowledged]');
        assert(await ack.evaluate(el=>el.required && !el.checked && !el.form.checkValidity()));
        await ack.press('Space');
        assert(await review.evaluate(form=>form.checkValidity()));
        await review.evaluate(form=>form.addEventListener('submit',event=>{
            event.preventDefault();
            window.captured = [...new FormData(form,event.submitter)];
        },{once:true}));
        await review.locator('button[type=submit]:not([name=refresh_preview])').press('Enter');
        const entries = await page.evaluate(()=>window.captured);
        assert(entries.length<30 && !entries.some(([key])=>key.startsWith('dispositions[')));
        assert.equal(entries.filter(([key])=>key==='dispositions_json').length,1);
        const sent = Object.fromEntries(entries);
        assert.equal(sent.acknowledged,'1');
        assert.equal(sent.target_type,'clinic_hours');
        assert.equal(sent.proof_token,'a'.repeat(64));
        assert.equal(entries.filter(([key])=>key==='proposed_dto_json').length,1);
        assert.equal(sent.proposed_dto_json,data.proposal);
        assert.deepEqual(JSON.parse(sent.proposed_dto_json).working_days,['monday']);
        assert.deepEqual(JSON.parse(sent.dispositions_json),Object.fromEntries(ids.map(id=>[id,{action:'retain',reason:reason(id)}])));
    }
}).catch(error=>{console.error(error);process.exitCode=1;});
