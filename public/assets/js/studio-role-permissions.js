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

    category.addEventListener('change', refresh);
    review.addEventListener('click', () => {
        reviewing = !reviewing;
        refresh();
    });
    for (const {group, edit} of groups) {
        edit.addEventListener('click', () => {
            reviewing = false;
            category.value = group.dataset.permissionModule;
            refresh();
            category.focus();
        });
        group.addEventListener('change', refresh);
        // Studio management applies a category action without dispatching checkbox changes.
        group.addEventListener('click', event => {
            if (event.target.closest('[data-permission-select]')) refresh();
        });
    }
    // After Studio validates, its usual first checkbox may be in a filtered-out category.
    form.parentElement.addEventListener('submit', event => {
        if (event.target === form && !error.hidden && category.value) {
            form.querySelector('[data-permission-module]:not([hidden]) .permission-checkbox')?.focus();
        }
    });
    function resetView() {
        reviewing = false;
        category.value = '';
        error.hidden = true;
        refresh();
    }
    form.addEventListener('reset', () => queueMicrotask(resetView));
    form.closest('dialog')?.addEventListener('close', resetView);
    window.addEventListener('pageshow', refresh);
    refresh();
    tools.hidden = false;
});
