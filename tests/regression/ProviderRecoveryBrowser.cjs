// Offline registered-route HTML or the isolated provider-live loopback fixture.
exports.install = async (page, scenario) => {
    await page.addInitScript(interrupt => {
        const clone = Node.prototype.cloneNode;
        let count = 0;
        Node.prototype.cloneNode = function (...args) {
            if (this.matches?.('.provider-allocation-row')) {
                const template = document.querySelector('[data-provider-recovery] template[data-provider-allocation-template]');
                if (template?.content.contains(this)) {
                    if (++count === 1) {
                        window.firstCloneAfterLayout = template.closest('form').dataset.clinicDateBound === '1';
                    }
                    if (interrupt && count === 2 && !sessionStorage.providerInterrupted) {
                        sessionStorage.providerInterrupted = "1";
                        window.secondCloneFailed = true;
                        throw new Error('Synthetic second clone failure');
                    }
                }
            }
            return clone.apply(this, args);
        };
    }, scenario === 'interrupt');
};

exports.serialize = async (page, locale, scenario, live = false, lineId = null) => page.evaluate(({locale, scenario, live, lineId}) => {
    const check = (ok, message) => { if (!ok) throw new Error(scenario + ' ' + message); };
    check(document.documentElement.dir === (locale === 'ar' ? 'rtl' : 'ltr'), 'direction');
    const form = document.querySelector('[name="provider_recovery_pending"]')?.form;
    check(form, 'pending form');
    if (!live) {
        const studio = ['studioMethod', 'interrupt', 'retry'].includes(scenario);
        check(document.documentElement.lang === locale, 'language');
        check(document.querySelectorAll('[name="provider_recovery_pending"]').length === 1, 'unique recovery');
        check(form.method === 'post' && new URL(form.action).pathname === '/finance/store', 'store action');
        check(studio ? form.matches('[data-studio-finance-entry]')
            : form.id === 'patientPaymentDrawerForm' && form.closest('#patientPaymentDrawer[aria-hidden="false"]'),
            'recovery destination');
        const summary = (studio ? form.closest('.finance-entry-workspace') : form)?.querySelector('[data-native-errors]');
        check(summary?.getClientRects().length && form.getClientRects().length, 'visible retry');
        if (!studio) {
            const sibling = document.getElementById('patientChargeDrawerForm');
            check(sibling && !sibling.querySelector('[name="provider_split_enabled"]').checked
                && ![...new FormData(sibling).values()].includes('First'), 'unrelated invoice drawer');
        }
    }
    if (form.id === 'patientPaymentDrawerForm') check(window.firstCloneAfterLayout, 'layout binding');
    const field = selector => form.querySelector(selector);
    const input = (el, value) => {
        el.value = value;
        el.dispatchEvent(new Event('input', {bubbles:true}));
        el.dispatchEvent(new Event('change', {bubbles:true}));
    };
    let submits = 0;
    let sent;
    form.addEventListener('submit', e => {
        submits++;
        if (!e.defaultPrevented) sent = new URLSearchParams(new FormData(form)).toString();
        if (!live) e.preventDefault();
    });
    const rows = form.querySelectorAll('.provider-allocation-row');
    const line = field(lineId ? '[data-clinical-charge-line][value="'+lineId+'"]'
        : '[data-clinical-charge-line][data-amount="100.00"]');
    if (scenario === 'interrupt' || scenario === 'paymentInterrupt') {
        check(window.secondCloneFailed && rows.length === 1, 'fault');
        if (scenario === 'paymentInterrupt') {
            input(field('[name="amount_original"]'), '100');
        } else {
            line.click();
            check(line.checked && field('[data-clinical-charge-picker]').dataset.reselect === '1', 'clinical selection');
        }
    } else {
        check(rows.length === 2, 'both rows');
        if (scenario === 'retry') {
            check(line.checked, 'selection restored');
        } else {
            input(field('[name="amount_original"]'), '100');
        }
        const row = rows[1];
        const toggle = row.querySelector('.provider-paid-toggle');
        if (scenario.endsWith('Method')) {
            if (!toggle.checked) toggle.click();
            const method = row.querySelector('.provider-paid-method');
            check(method.required && method.value === '' && method.selectedIndex >= 0, 'method prompt');
            form.requestSubmit();
            check(!submits && method.validity.valueMissing, 'native method validation');
            input(method, 'card');
        } else if (scenario !== 'retry') {
            const date = row.querySelector('.provider-paid-date');
            check(date.dataset.clinicDateInputBound === '1', 'clone binding');
            input(date, '31/04/2026');
            form.requestSubmit();
            check(submits === 1 && !sent && date.validity.customError, 'calendar rejection');
            if (scenario === 'date') input(date, '30/04/2026');
            else if (scenario === 'paymentOff') toggle.click();
            else field('[name="provider_split_enabled"]').click();
            check(!date.validity.customError && date.disabled === (scenario !== 'date'), 'date recovery');
        }
    }
    form.requestSubmit();
    check(sent, 'submit failed ' + [...form.querySelectorAll(':invalid')].map(el => el.name));
    if (!live) {
        const data = new URLSearchParams(sent);
        for (const name of ['rendered_context', 'source_modal', 'patient_id', 'transaction_type']) {
            check(data.getAll(name).length === 1, 'unique ' + name);
        }
        if (scenario === 'interrupt') {
            const keys = [...data.keys()].filter(key => key.startsWith('provider_'));
            check(keys.length === 1 && keys[0] === 'provider_recovery_pending', 'partial provider data');
        }
    }
    return sent;
}, {locale, scenario, live, lineId});
