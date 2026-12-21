(() => {
    'use strict';
    const name = document.getElementById('clinic-terminate-name');
    const dialog = document.getElementById('clinic-terminate');
    const button = dialog.querySelector('button[type=submit]');
    name.addEventListener('input', () => { button.disabled = name.value !== name.dataset.clinicName; });
    dialog.addEventListener('close', () => { name.value = ''; button.disabled = true; });

    function markSection() {
        for (const anchor of document.querySelectorAll('.clinic-sections a')) {
            if (anchor.hash === location.hash) anchor.setAttribute('aria-current', 'location');
            else anchor.removeAttribute('aria-current');
        }
    }
    window.addEventListener('hashchange', markSection);
    markSection();
    for (const row of document.querySelectorAll('[data-clinic-invoice]')) {
        row.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.target.closest('a,button,input,select,textarea') ||
                    window.getSelection()?.toString()) return;
            const link = row.querySelector('a[href]');
            if (!link) return;
            if (event.ctrlKey || event.metaKey) window.open(link.href, '_blank', 'noopener');
            else link.click();
        });
    }
})();
