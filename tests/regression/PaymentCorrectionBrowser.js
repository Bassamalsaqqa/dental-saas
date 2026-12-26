// Run on the initial landing from Patient → Finances in a preflight-verified synthetic clinic.
// Pass {receipt: 618} for a reversible, refundable receipt or {viewer: true} on a direct refund/adjustment.
(async ({receipt, viewer = false}) => {
    if (!['127.0.0.1', 'localhost'].includes(location.hostname)) throw Error('Synthetic loopback only');
    if (!/^\/finance\/\d+$/.test(location.pathname)) throw Error('Open a finance document first');
    const failures = [];
    const check = (ok, rule) => { if (!ok) failures.push(rule); };
    const ar = document.documentElement.lang === 'ar';
    await document.fonts.ready;
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    check(document.documentElement.scrollWidth <= innerWidth + 1, 'horizontal overflow');
    if (viewer) {
        const notice = document.querySelector('.fr-actions .form-notice')?.textContent || '';
        check(!document.querySelector('.fr-actions a[href*="/edit"]'), 'viewer offered edit');
        check((ar ? /مسؤول العيادة/ : /clinic manager/i).test(notice), 'missing handoff');
        check(!(ar ? /الملاحظات/ : /notes/i).test(notice), 'viewer instructed to edit notes');
        return failures;
    }
    if (!Number.isSafeInteger(receipt) || receipt < 1) throw Error('Provide a synthetic receipt ID');
    const panel = document.getElementById('selected-receipt-actions');
    const visible = node => {
        if (!node) return false;
        const box = node.getBoundingClientRect();
        return box.top >= 0 && box.bottom <= innerHeight && box.left >= 0 && box.right <= innerWidth
            && [box.top + 1, box.bottom - 1].every(y => node.contains(document.elementFromPoint(box.x + box.width / 2, y)));
    };
    check(panel && document.activeElement === panel, 'focus on selected correction');
    check(document.getElementById('receipt-' + receipt)?.matches('[aria-current=true]'), 'wrong history row');
    const number = panel?.querySelector('strong bdi');
    check(number?.textContent === '#' + receipt && visible(number), 'selected receipt identity');
    const amounts = [...(panel?.querySelectorAll('bdi') || [])].filter(el => /\d+\.\d{2}/.test(el.textContent));
    check(amounts.length && amounts.every(visible), 'visible booked and reversible amounts');
    for (const attr of ['data-finance-void-payment', 'data-preselect-receipt']) {
        const matches = document.querySelectorAll('button[' + attr + '="' + receipt + '"]');
        check(matches.length === 1 && panel?.contains(matches[0]) && visible(matches[0])
            && matches[0].getBoundingClientRect().height >= 44 && !matches[0].disabled, 'one visible action ' + attr);
    }
    check(document.querySelectorAll('[data-finance-open="refundModal"]').length === 1, 'no second refund entry');
    const label = panel?.querySelector('[data-preselect-receipt] bdi');
    check(label?.textContent === '#' + receipt && label.dir === 'ltr' && label.getClientRects().length === 1
        && getComputedStyle(label).whiteSpace === 'nowrap', 'unbroken refund identifier');
    return failures;
})
