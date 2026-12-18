// Synthetic edit page only. Return successful controls for a routed fixture POST.
const assert = require('node:assert/strict');

module.exports = async function serializeTreatment(page, locale) {
    const form = page.locator('#treatment-form');
    assert.equal(await page.locator('html').getAttribute('dir'),locale==='ar'?'rtl':'ltr');
    assert.equal(await form.locator('[name^="charge_"]').count(),0);
    await form.getByText('Synthetic charge',{exact:false}).waitFor();
    await form.locator('#description').fill('Unrelated description '+locale);
    const usage = form.locator('#usageEnabled');
    await usage.press('Space');
    await form.locator('#usageSection').waitFor();
    await usage.press('Space');
    await form.locator('#usageSection').waitFor({state:'hidden'});
    assert(await page.evaluate(()=>document.body.scrollWidth<=innerWidth));
    return form.evaluate(form=>new URLSearchParams(new FormData(form)).toString());
};
