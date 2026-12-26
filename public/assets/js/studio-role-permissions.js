// The original checkboxes remain the only submitted permission values, even during review.
document.querySelectorAll('[data-role-form] [data-permission-tools]').forEach(tools => {
    const form = tools.closest('form');
    const category = tools.querySelector('select');
    const review = tools.querySelector('[data-permission-review]');
    const reviewLabel = review.textContent;
    const retained = tools.querySelector('[data-permission-retained]');
    const error = form.querySelector('[data-role-error]');
    const lists = new Intl.ListFormat(document.documentElement.lang, {type: 'unit'});
    const groups = Array.from(form.querySelectorAll('[data-permission-module]'), group => ({
        group,
        inputs: [...group.querySelectorAll('.permission-checkbox')],
        edit: group.querySelector('[data-category-edit]'),
        summary: group.querySelector('[data-category-review]'),
    }));
    let reviewing = false;

    function describe(input) {
        const label = input.closest('label').querySelector('strong').textContent.trim();
        if (form.dataset.roleMode !== 'edit' || input.checked === input.hasAttribute('data-saved')) return label;
        return label + ' (' + (input.checked ? tools.dataset.added : tools.dataset.removed) + ')';
    }

    function refresh() {
        let selected = 0, total = 0;
        for (const {group, inputs, edit, summary} of groups) {
            const count = inputs.filter(input => input.checked).length;
            selected += count;
            total += inputs.length;
            group.querySelector('[data-category-count]').textContent = count + ' / ' + inputs.length;
            group.querySelector('[data-category-actions]').hidden = reviewing;
            group.querySelector('.permission-grid').hidden = reviewing;
            edit.hidden = summary.hidden = !reviewing;
            if (reviewing) {
                const choices = inputs.filter(input => input.checked || input.hasAttribute('data-saved'));
                group.hidden = !choices.length;
                summary.textContent = lists.format(choices.map(describe));
            } else {
                group.hidden = !!category.value && category.value !== group.dataset.permissionModule;
            }
        }
        tools.querySelector('[data-permission-count]').textContent = selected + ' / ' + total;
        if (retained) retained.hidden = selected > 0;
        if (selected) error.hidden = true;
        category.parentElement.hidden = reviewing;
        review.textContent = reviewing ? review.dataset.back : reviewLabel;
        review.disabled = !reviewing && !selected;
    }

    const manual = new Set();
    const duties = form.querySelector('[data-duties]');
    const doctor = form.elements.namedItem('is_doctor');
    const medical = form.elements.namedItem('is_medical');
    if (doctor) {
        form.addEventListener('change', ({target}) => {
            if (target.matches('.permission-checkbox')) manual.add(target);
            if (target !== doctor && target.name !== 'is_medical') return;
            manual.add(doctor);
            if (target === doctor && doctor.checked) medical.value = '1';
            if (target.name === 'is_medical' && medical.value === '0') {
                if (doctor.disabled) medical.value = '1';
                else doctor.checked = false;
            }
        });
    }
    if (duties) {
        const name = form.elements.namedItem('name');
        const note = duties.querySelector('[data-manager-note]');
        let suggested = '';
        form.addEventListener('reset', () => {
            manual.clear();
            note.hidden = true;
        });
        duties.addEventListener('change', () => {
            const selected = [...duties.querySelectorAll('input:checked')];
            const grants = new Set(selected.flatMap(input => input.dataset.grants.split(',')));
            for (const {inputs} of groups) {
                for (const input of inputs) {
                    if (!input.disabled && !manual.has(input)) input.checked = grants.has(input.value);
                }
            }
            if (!name.value || name.value === suggested) {
                const labels = selected.map(input => input.closest('label').textContent.trim());
                suggested = labels.length ? duties.dataset.team + ' · ' + lists.format(labels) : '';
                name.value = suggested;
            }
            note.hidden = !selected.some(input => input.value === 'managerDuty');
            if (!manual.has(doctor)) {
                doctor.checked = selected.some(input => input.value === 'doctorDuty');
                medical.value = doctor.checked ? '1' : '0';
            }
            reviewing = grants.size > 0;
            refresh();
        });
        duties.hidden = false;
    }

    category.addEventListener('change', refresh);
    review.addEventListener('click', () => {
        reviewing = !reviewing;
        refresh();
    });
    for (const {group, edit, inputs} of groups) {
        edit.addEventListener('click', () => {
            reviewing = false;
            category.value = group.dataset.permissionModule;
            refresh();
            category.focus();
        });
        group.addEventListener('change', refresh);
        group.addEventListener('click', event => {
            const action = event.target.closest('[data-permission-select]');
            if (!action) return;
            for (const input of inputs) {
                if (!input.disabled) {
                    input.checked = action.dataset.permissionSelect === '1';
                    if (duties) manual.add(input);
                }
            }
            refresh();
        });
    }
    function resetView() {
        reviewing = false;
        category.value = '';
        error.hidden = true;
        refresh();
    }
    form.addEventListener('reset', () => queueMicrotask(resetView));
    form.closest('dialog')?.addEventListener('close', resetView);
    // Ordinary navigation already initialized below. Reload and history may restore native choices.
    window.addEventListener('pageshow', event => {
        if (event.persisted || performance.getEntriesByType('navigation')[0]?.type !== 'navigate') refresh();
    });
    refresh();
    tools.hidden = false;
});
