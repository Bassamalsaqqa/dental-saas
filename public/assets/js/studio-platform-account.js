(() => {
    'use strict';
    const config = JSON.parse(document.getElementById('platform-account-config').textContent);
    const clinic = document.getElementById('addMembershipClinic');
    const role = document.getElementById('addMembershipRole');
    function hydrate() {
        const revision = clinic.selectedOptions[0]?.dataset.revision || '';
        clinic.form.elements.record_revision.value = revision;
        const rows = revision ? config.roles.filter(row => row.clinic === null || row.clinic === Number(clinic.value)) : [];
        role.replaceChildren(new Option(config.choose, ''));
        for (const row of rows) role.append(new Option(row.name, row.id));
        role.disabled = !rows.length;
        role.dispatchEvent(new Event('change', {bubbles:true}));
        const submit = role.form.querySelector('button[type=submit]');
        submit.disabled = !rows.length;
    }
    if (clinic && role) {
        clinic.addEventListener('change', hydrate);
        hydrate();
    }
    for (const row of document.querySelectorAll('[data-membership-dialog]')) {
        row.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 ||
                    event.target.closest('a,button,input,select,textarea,label,summary,[popover]') || String(getSelection()).length) return;
            row.querySelector('[data-dialog]')?.click();
        });
    }
})();
