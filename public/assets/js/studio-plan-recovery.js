(() => {
    'use strict';
    const dialog = document.getElementById('platform-plan-create-dialog');
    const form = document.getElementById('platform-plan-form');
    if (form?.hasAttribute('data-recovered') || dialog?.dataset.openOnLoad === 'true') {
        // Correcting a rejected field must not implicitly repeat the POST.
        form?.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.isComposing && event.target.matches('input')) event.preventDefault();
        });
    }
    if (dialog?.dataset.openOnLoad !== 'true') {
        // Refresh the authorized page without replaying an already consumed result.
        // The native dialog owns this cleanup itself when a draft is discarded.
        const page = new URL(location.href);
        page.searchParams.delete('retry');
        history.replaceState(history.state, '', page);
        return;
    }

    // The toolbar is inert while the recovered create dialog is open.
    const fullPage = dialog.querySelector('footer > a');
    const language = document.querySelector('a.language-switch[data-retry-language]')?.cloneNode(true);
    if (fullPage && language) {
        language.className = 'button secondary';
        fullPage.after(language);
    }

    // The native dialog already guards edits made since recovery. Also protect the
    // original draft on reload or Back, except for its own continuation links.
    let continuation = null;
    for (const link of [language, fullPage]) {
        if (!link || !new URL(link.href).searchParams.get('retry')) continue;
        const retryHref = link.href;
        link.addEventListener('click', event => {
            if (dialog.hasAttribute('aria-busy')) {
                event.preventDefault();
                return;
            }
            if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey
                || event.button !== 0 || (link.target && link.target !== '_self') || link.href !== retryHref) return;
            continuation = event;
        });
    }
    window.addEventListener('beforeunload', event => {
        // Consume this click even if the native guard prompts and the user stays.
        const click = continuation;
        continuation = null;
        if (click && !click.defaultPrevented) return;
        if (dialog.open && !event.defaultPrevented && !dialog.hasAttribute('aria-busy')) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    window.addEventListener('pageshow', () => { continuation = null; });
})();
