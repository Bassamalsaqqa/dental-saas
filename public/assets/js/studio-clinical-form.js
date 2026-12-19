(() => {
    'use strict';
    const form = document.getElementById('examination-form');
    if (!form) return;

    const patient = document.getElementById('patientSelect');
    const fixedGender = form.querySelector('[data-history-gender]')?.dataset.historyGender;
    const details = document.getElementById('healthUpdateDetailsWrap');
    const notes = document.getElementById('health_update_details');
    const toggles = [...form.querySelectorAll('.health-update-toggle')];
    let previousPatient = patient?.value;

    function detailState() {
        const enabled = toggles.some(input => !input.disabled && input.checked);
        details.hidden = !enabled;
        notes.disabled = !enabled;
    }

    function patientState() {
        // Search and Escape change the select silently. Only a committed
        // change or explicit clear should discard the prior patient's answers.
        if (previousPatient && previousPatient !== patient.value) {
            toggles.forEach(input => { input.checked = false; });
            notes.value = '';
        }
        previousPatient = patient?.value;
        const gender = (patient?.selectedOptions[0]?.dataset.gender || fixedGender || '').toLowerCase();
        const show = gender === '' || gender === 'female';
        form.querySelectorAll('[data-pregnancy-only]').forEach(item => {
            item.hidden = !show;
            item.querySelectorAll('input').forEach(input => {
                input.disabled = !show;
                if (!show && input.type === 'checkbox') input.checked = false;
            });
        });
        detailState();
    }

    toggles.forEach(input => input.addEventListener('change', detailState));
    patient?.addEventListener('change', patientState);
    form.addEventListener('reset', () => queueMicrotask(() => {
        previousPatient = patient?.value;
        patientState();
    }));
    patientState();
})();
