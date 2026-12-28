(() => {
'use strict';
if (window.studioPatientContextBound) return;
window.studioPatientContextBound = true;

// A restored page may belong to a different operator or clinic. Keep private
// content covered until the same permission-protected endpoint confirms it.
function guardPatientContext() {
    const meta = document.querySelector('meta[name="studio-context"]');
    const form = document.querySelector('[data-patient-create-form]');
    const path = document.querySelector('[data-patient-context-url]')?.dataset.patientContextUrl
        || form?.action.replace(/\/store$/, '/create').replace(/\/update$/, '/edit');
    if (!meta?.content || !path) return;
    const target = new URL(path, location.href);
    if (target.origin !== location.origin) return;
    target.searchParams.set('verify_context', '1');
    let generation = 0;
    let fallback;
    function conceal() {
        ++generation;
        document.body.style.visibility = 'hidden';
        fallback?.remove();
    }
    async function verify() {
        const current = ++generation;
        let denied = false;
        try {
            const response = await fetch(target, {
                headers: {'X-Studio-Context': meta.content, 'X-Requested-With': 'XMLHttpRequest'},
                credentials: 'same-origin', cache: 'no-store', redirect: 'manual', signal: AbortSignal.timeout(10000)
            });
            denied = response.type === 'opaqueredirect' || [401,403,404].includes(response.status);
            if (response.ok) {
                const result = await response.json();
                if (current !== generation) return;
                if (result.context === meta.content) {
                    document.body.style.visibility = '';
                    document.dispatchEvent(new Event('studio:patient-context-verified'));
                    return;
                }
                denied = true;
            }
        } catch {}
        if (current !== generation) return;
        // Retry only the read on a network failure. A changed session requires
        // a fresh page, even when the operator cancels the browser leave prompt.
        fallback = document.createElement('dialog');
        fallback.className = 'help-dialog';
        fallback.style.visibility = 'visible';
        const button = document.createElement('button');
        button.className = 'button primary';
        button.textContent = meta.dataset.reload;
        if (denied) fallback.append(meta.dataset.context);
        fallback.append(button);
        fallback.addEventListener('cancel', event => event.preventDefault());
        button.addEventListener('click', () => {
            if (denied) return location.reload();
            fallback.remove();
            verify();
        });
        document.body.append(fallback);
        fallback.showModal();
    }
    window.addEventListener('pagehide', conceal);
    window.addEventListener('pageshow', event => { if (event.persisted) verify(); });
    document.addEventListener('visibilitychange', () => document.hidden ? conceal() : verify());
}

document.addEventListener('DOMContentLoaded', () => {
    guardPatientContext();
    if (!location.hash && document.activeElement === document.body
        && window.matchMedia?.('(pointer:fine) and (min-width:801px)').matches) {
        document.getElementById('directory-search')?.focus({preventScroll:true});
    }
});
})();
