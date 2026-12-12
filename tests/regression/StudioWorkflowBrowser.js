// Evaluate in a signed-in, populated synthetic Studio page after requests settle.
// Returns counts only. Never submits a form or changes a selection.
(() => {
    if (!['127.0.0.1', 'localhost'].includes(location.hostname)) throw Error('Synthetic loopback only');
    const all = selector => Array.from(document.querySelectorAll(selector));
    const failures = [];
    const check = (condition, rule) => { if (!condition) failures.push(rule); };
    check(document.querySelector('main') && !location.pathname.includes('/auth/'), 'signed-in page');
    check(document.documentElement.scrollWidth <= innerWidth + 1, 'horizontal overflow');
    check((document.documentElement.lang === 'ar') === (document.documentElement.dir === 'rtl'), 'direction');
    for (const select of all('#clinical-size,#directory-size,#money-length,#stock-size,#records-size')) {
        check(select.value === '100', select.id);
    }
    for (const retry of all('[id$="-retry"]')) check(!retry.getClientRects().length, retry.id);
    const rows = all('tbody tr');
    if (['/patients', '/treatments', '/finance', '/examinations'].includes(location.pathname)) {
        check(rows.length > 0 && rows.some(row => row.querySelector('button,a')), 'actionable records');
    }
    if (location.pathname === '/settings') {
        check(all('.settings-navigation [aria-current="page"]').length === 1, 'one active setting');
        check(!document.querySelector('.settings-subnavigation'), 'single navigation');
    }
    if (location.pathname === '/finance/statements' && !location.search.includes('date=')) {
        check(all('input[type=date]').every(field => !field.value), 'all history');
    }
    return {width: innerWidth, locale: document.documentElement.lang, rows: rows.length, failures};
})()
