// On the same synthetic clinic detail and SQL fixture used for StudioWorkflowBrowser,
// run this before opening disclosures. Only temporary DOM copies are changed.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');

module.exports = async function checkSubscriptionFailures(page, fixture) {
    const audit = readFileSync(join(__dirname, 'StudioWorkflowBrowser.js'), 'utf8').trim();
    assert(audit.endsWith(')()'));
    const run = () => page.evaluate(audit.slice(0, -2) + '(location.pathname+location.search,' + JSON.stringify(fixture) + ')');
    assert.deepEqual((await run()).failures, []);
    const facts = '#clinic-subscription > dl';
    const dates = 'direct subscription status and dates';
    const probes = [
        ['#clinic-subscription header .clinic-state', 'wrong', dates],
        ['.clinic-heading', 'button', 'informational clinic identity'],
    ];
    if (fixture.subscription_state !== 'missing') {
        probes.push([facts, 'empty', dates], [facts + ' > div:last-child dd', 'wrong', dates]);
    }
    if (fixture.renew_today) probes.push(['#clinic-subscription [name=renew_today]', 'disable', 'only subscription extension']);
    if (fixture.subscription_state === 'grace') probes.push([facts + ' + p.form-notice', 'wrong', 'independent grace deadline']);

    for (const [selector, mutation, rule] of probes) {
        const restore = await page.locator(selector).evaluateHandle((original, mutation) => {
            const copy = original.cloneNode(true);
            if (mutation === 'button') {
                const disclosure = document.createElement('details');
                disclosure.append(document.createElement('button'));
                copy.append(disclosure);
            }
            else if (mutation === 'disable') copy.disabled = true;
            else copy.textContent = mutation === 'empty' ? '' : 'Incorrect';
            original.replaceWith(copy);
            return () => copy.replaceWith(original);
        }, mutation);
        try {
            assert((await run()).failures.includes(rule), 'Undetected ' + mutation + ' at ' + selector);
        } finally {
            await restore.evaluate(undo => undo());
            await restore.dispose();
        }
    }
    assert.deepEqual((await run()).failures, []);
};
