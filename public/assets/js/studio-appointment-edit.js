// Error links point to the native controls until the searchable pickers are ready.
(() => {
    const notice = document.querySelector('.form-notice[role="alert"][autofocus]');
    notice?.addEventListener('click', event => {
        const link = event.target.closest('a[href^="#"]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const id = link.hash.slice(1);
        const field = document.getElementById(id + '-search') || document.getElementById(id);
        if (!field) return;
        event.preventDefault();
        if (!field.disabled) {
            field.focus();
            return;
        }
        const retry = document.getElementById('booking-slot-retry');
        if (id === 'appointmentTime' && retry && !retry.hidden) retry.focus();
        else field.closest('.form-field')?.scrollIntoView({block: 'center'});
    });
})();
