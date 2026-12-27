// Reload and language change share the next single-use draft, with its original deadline.
(() => {
    const next = document.querySelector('[data-transfer-retry]')?.dataset.transferRetry;
    if (next) {
        const url = new URL(location.href);
        url.searchParams.set('retry', next);
        history.replaceState(history.state, '', url);
    }

    const form = document.querySelector('#ic-transfer');
    if (form) {
        // A cached document may belong to a different operator, including its defaults.
        window.addEventListener('pagehide', () => { document.documentElement.hidden = true; });
        const traversing = performance.getEntriesByType('navigation')[0]?.type === 'back_forward';
        if (traversing) form.hidden = true;
        window.addEventListener('pageshow', event => {
            if (event.persisted) {
                location.reload();
            } else if (traversing) {
                // Browser history restoration can run after pageshow. Reset also resyncs the picker.
                setTimeout(() => {
                    form.reset();
                    setTimeout(() => { form.hidden = false; }, 0);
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
