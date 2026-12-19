// Leave the GET form usable if scripts are unavailable or focus is already in the fields.
(() => {
    const button = document.querySelector('.visit-desk .visit-options');
    const fields = document.getElementById('visit-filter-row');
    if (!button || !fields) return;

    function show(open) {
        fields.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
    }

    button.hidden = false;
    show(fields.contains(document.activeElement));
    button.addEventListener('click', () => show(fields.hidden));
    fields.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
        event.preventDefault();
        show(false);
        button.focus();
    });
})();
