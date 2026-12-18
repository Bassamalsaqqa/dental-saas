// Evaluate on an offline synthetic clinic detail capture after keyboard launch
// and Restore confirmation. Inspect the final review without submitting it.
(function checkClinicAdministratorReview() {
    const form = document.querySelector('#clinic-admin-restore[open] form');
    const review = document.querySelector('#clinic-final-review[open]');
    const check = (ok, label) => { if (!ok) throw Error(label); };
    check(location.href === 'about:blank' && form && review, 'Expected offline restoration review');
    const clinic = new URL(form.action).pathname.match(/\/clinics\/(\d+)\/admin\/restore$/)?.[1];
    const user = form.elements.user_id.value;
    check(clinic && /^[1-9]\d*$/.test(user) && user === form.elements.expected_designated_admin_id.value,
        'Expected designated administrator');
    const values = [...review.querySelectorAll('[data-clinic-review-values] > *')];
    const text = values.map(node => node.textContent.trim());
    check(values.length === 4 && values.every(node => !node.childElementCount), 'Plain text review rows');
    check(text[1] === form.querySelector('h3').textContent.trim()
        && text[1].startsWith(`\u2066#${clinic}\u2069 · `), 'Clinic identity');
    check(text[2] === document.querySelector('#clinic-admin-restore-title').textContent.trim(),
        'Localized restoration action');
    check(text[3] === form.querySelector('[data-review-admin]').textContent.trim()
        && text[3].startsWith(`\u2066#${user}\u2069 · `), 'Administrator identity');
    check(review.scrollWidth <= review.clientWidth + 1, 'Review fits viewport');
    return true;
})
