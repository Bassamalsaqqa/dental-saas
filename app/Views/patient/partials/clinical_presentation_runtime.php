<script>
    // Select only the charge the operator chose. Preserve the link when the drawer is unavailable.
    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-patient-charge-line-open]');
        if (!trigger || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
            || event.shiftKey || event.altKey || !window.AppDrawer?.open) return;
        const drawer = document.getElementById('patientChargeDrawer');
        const form = document.getElementById('patientChargeDrawerForm');
        if (!drawer || !form) return;
        const choices = Array.from(form.querySelectorAll('[data-clinical-charge-line]'));
        const selected = choices.find(box => !box.disabled && box.value === trigger.dataset.chargeLineId);
        if (!selected) return;
        event.preventDefault();
        for (const box of choices) {
            box.checked = box === selected;
            box.dispatchEvent(new Event('change', {bubbles: true}));
        }
        window.initFinanceCalculators?.(form);
        window.AppDrawer.open(drawer.id, trigger);
    });
</script>
