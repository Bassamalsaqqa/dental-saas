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
    if (forms.length || review) {
        // A cached document may belong to a different operator, including its defaults.
        window.addEventListener('pagehide', () => { document.documentElement.hidden = true; });
        const traversing = performance.getEntriesByType('navigation')[0]?.type === 'back_forward';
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

/* Native correction-document links; no new financial action. */
(()=>{'use strict';for(const row of document.querySelectorAll('.ic-record-row[data-href]')){row.addEventListener('click',event=>{if(event.target.closest('a,button,input,select,textarea')||getSelection()?.toString())return;const link=row.querySelector('a[href]');if(!link)return;if(event.ctrlKey||event.metaKey||event.shiftKey)window.open(link.href,'_blank','noopener');else location.assign(link.href);});}})();
