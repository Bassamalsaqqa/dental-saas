// Run on a populated synthetic signed examination or protected invoice edit or transaction creation page.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');

module.exports = async function checkCorrectionFailures(page) {
    const audit = readFileSync(join(__dirname, 'StudioWorkflowBrowser.js'), 'utf8');
    const run = () => page.evaluate(audit).then(result => result.failures);
    assert.deepEqual(await run(), []);
    const clinical = new URL(page.url()).pathname.startsWith('/examination/');
    const creation = /^\/finance\/(income\/)?create$/.test(new URL(page.url()).pathname);
    if (creation) {
        for (const selector of ['#entry-description', '#discountAmount']) {
            assert(await page.evaluate(selector => {
                const field = document.querySelector(selector);
                const panel = field.closest('details');
                const open = panel.open;
                panel.open = false;
                field.dispatchEvent(new Event('invalid'));
                const reopened = panel.open;
                panel.open = open;
                return reopened;
            }, selector), 'reopen invalid field');
        }
    }
    const root = creation ? 'main form.finance-entry-form' : clinical ? '#clinical-review > details' : 'fieldset.finance-entry-locked';
    const probes = creation ? [
        ['', 'action', 'https://example.invalid/finance/store', 'finance creation form'],
        ['#entry-notes', 'required', ''], ['#discountAmount', 'required', ''],
        ['[name=discount_mode]', 'name', 'other'],
        ...['#amountOriginal','#entry-type','#currencySelect','#paymentMethod','#entry-transaction_date',
            '#totalAmountLive','[data-entry-submit]','[data-form-cancel]'].map(selector =>
                [selector, 'hidden', '', 'direct transaction fields and actions']),
    ] : clinical ? [
        ['form', 'action', '/examination/0/clinical-note/entered-in-error'],
        ['form', 'method', 'get'], ['input:first-child', 'value', ''],
        ['[name=error_revision]', 'value', '0'], ['[name=confirm_error]', 'required', null],
        ['[name=confirm_error]', 'checked', ''], ['[name=confirm_error]', 'preselect'], ['button', 'formaction', '/'],
        ['button', 'disabled', ''], ['a', 'href', '#other'],
    ] : [
        ['', 'disabled', null], ['#entry-notes', 'name', 'other'],
        ['#discountAmount', 'name', 'other'], ['#taxPercentage', 'form', 'other'],
        ['#invoiceInternalNote', 'readonly', ''], ['[data-entry-submit]', 'disabled', ''],
    ];
    probes.push(['summary', 'text', 'Other'], ['', 'duplicate'], ['', 'extra'], ['', 'required']);
    for (const [selector, mutation, value, rule] of probes) {
        const direct = !creation && ['#invoiceInternalNote','[data-entry-submit]'].includes(selector);
        const restore = await page.evaluateHandle(({root, selector, mutation, value, direct}) => {
            const area = document.querySelector(root);
            const panel = area.matches('details') ? area : area.querySelector('details');
            const original = selector ? (direct ? document : area).querySelector(selector) : area;
            if (!selector && ['duplicate','extra','required'].includes(mutation)) {
                const node = mutation === 'duplicate' ? panel.cloneNode(true) : document.createElement(mutation === 'required' ? 'input' : 'button');
                if (mutation === 'required') node.required = true;
                if (mutation === 'duplicate') panel.after(node);
                else { node.hidden = true; panel.append(node); }
                return () => node.remove();
            }
            const copy = original.cloneNode(true);
            if (mutation === 'preselect') copy.checked = true;
            else if (mutation === 'text') copy.textContent = value;
            else if (value === null) copy.removeAttribute(mutation);
            else copy.setAttribute(mutation, value);
            original.replaceWith(copy);
            return () => copy.replaceWith(original);
        }, {root, selector, mutation, value, direct});
        try {
            assert((await run()).includes(rule || (direct ? 'direct internal note and save' : 'no concealed workflows')),
                selector + ' ' + mutation);
        } finally {
            await restore.evaluate(fn => fn());
            await restore.dispose();
        }
        assert.deepEqual(await run(), []);
    }
    return probes.length;
};
