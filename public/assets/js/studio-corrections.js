// Reload and language change share the next single-use draft, with its original deadline.
(() => {
    const next = document.querySelector('[data-transfer-retry]')?.dataset.transferRetry;
    if (next) {
        const url = new URL(location.href);
        url.searchParams.set('retry', next);
        history.replaceState(history.state, '', url);
    }

    const form = document.querySelector('#ic-transfer');
    const forms = document.querySelectorAll('.ic-wrap form');
    const review = document.querySelector('[data-correction-return]');
    const issued = document.querySelector('#issued-history');
    // Remember only the keyboard position in this entry, never a document or patient identifier.
    const links = issued?.querySelectorAll('a[href]');
    links?.forEach((link, index) => link.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        history.replaceState({...history.state, issuedPosition:index}, '');
    }));
    if (forms.length || review || issued) {
        // A cached document may belong to a different operator, including its defaults.
        window.addEventListener('pagehide', () => { document.documentElement.hidden = true; });
        const traversing = performance.getEntriesByType('navigation')[0]?.type === 'back_forward'
            || (issued && Number.isInteger(history.state?.issuedPosition));
        const position = issued ? history.state?.issuedPosition : undefined;
        if (Number.isInteger(position)) {
            const {issuedPosition, ...rest} = history.state;
            history.replaceState(rest, '');
        }
        // Hidden inputs reflect value into the attribute, so reset() alone cannot undo a change.
        const defaults = new Map();
        if (traversing) {
            for (const current of forms) {
                current.hidden = true;
                for (const field of current.querySelectorAll('input[type="hidden"]')) defaults.set(field, field.value);
            }
        }
        window.addEventListener('pageshow', event => {
            if (event.persisted) {
                // A review may be the response to an approval POST. Never replay it.
                if (review) location.replace(review.dataset.correctionReturn);
                else location.reload();
            } else if (traversing) {
                // Browser history restoration can run after pageshow. Reset also resyncs the picker.
                setTimeout(() => {
                    for (const [field, value] of defaults) field.value = value;
                    for (const current of forms) current.reset();
                    setTimeout(() => {
                        for (const current of forms) current.hidden = false;
                        if (issued && Number.isInteger(position)) (links[position] ?? issued).focus();
                    }, 0);
                }, 0);
            }
        });
    }

    const language = document.querySelector('a.language-switch');
    language?.addEventListener('click', async event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
        const destination = form?.elements.destination_patient;
        const edited = form && (form.elements.reason.value !== form.elements.reason.defaultValue
            || destination.value !== (destination.querySelector('option[selected]')?.value ?? ''));
        if (!next && !edited) return;
        event.preventDefault();
        if (edited) {
            const labels = form.dataset;
            if (!await window.StudioDialogs.confirm(labels.help, {
                title: labels.title, cancelLabel: labels.stay, confirmLabel: labels.discard, destructive: true,
            })) {
                language.focus();
                return;
            }
        }
        // Switching consumes the retry token. Do not leave a spent entry behind.
        if (next) location.replace(language.href);
        else location.assign(language.href);
    });
})();
