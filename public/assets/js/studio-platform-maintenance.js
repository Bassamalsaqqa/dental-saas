/* Review and refresh are native GETs. Only the explicit confirmation form can submit changes. */
(() => {
    'use strict';
    const shortcut = document.getElementById('maintenance-actions');
    const tools = shortcut.closest('details');
    const dialog = document.getElementById('maintenance-confirm');
    const form = dialog.querySelector('form');
    const acknowledgment = document.getElementById('maintenance-acknowledgment');
    let opener, submitting = false;

    function followSection() {
        if (location.hash !== '#' + shortcut.id) return;
        tools.open = true;
        shortcut.focus();
    }
    window.addEventListener('hashchange', followSection);
    followSection();

    for (const button of tools.querySelectorAll('[data-maintenance-action]')) {
        button.disabled = false;
        button.addEventListener('click', () => {
            if (submitting || dialog.open) return;
            opener = button;
            form.action = button.dataset.url;
            document.getElementById('maintenance-action-detail').textContent =
                document.getElementById(button.getAttribute('aria-describedby')).textContent;
            form.reset();
            dialog.showModal();
        });
    }
    form.addEventListener('submit', event => {
        if (!opener || submitting || event.defaultPrevented || acknowledgment.value !== 'CONFIRM'
            || form.action !== opener.dataset.url) {
            event.preventDefault();
            return;
        }
        submitting = true;
        form.setAttribute('aria-busy', 'true');
        for (const button of dialog.querySelectorAll('button')) button.disabled = true;
    });
    for (const type of ['cancel', 'studio:request-close']) {
        dialog.addEventListener(type, event => {
            if (submitting) event.preventDefault();
        });
    }
    dialog.addEventListener('close', () => {
        form.reset();
        form.removeAttribute('action');
        opener?.focus();
        opener = null;
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted && submitting) location.reload();
    });
})();
