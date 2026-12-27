// Reload and language change share the next single-use draft, with its original deadline.
(() => {
    const next = document.querySelector('[data-transfer-retry]')?.dataset.transferRetry;
    if (!next) return;
    const url = new URL(location.href);
    url.searchParams.set('retry', next);
    history.replaceState(history.state, '', url);
    // The switch consumes this page's reload token. Do not leave a spent entry behind.
    const language = document.querySelector('a.language-switch[data-retry-language]');
    language?.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
        event.preventDefault();
        location.replace(language.href);
    });
})();

/* Native correction-document links; no new financial action. */
(()=>{'use strict';for(const row of document.querySelectorAll('.ic-record-row[data-href]')){row.addEventListener('click',event=>{if(event.target.closest('a,button,input,select,textarea')||getSelection()?.toString())return;const link=row.querySelector('a[href]');if(!link)return;if(event.ctrlKey||event.metaKey||event.shiftKey)window.open(link.href,'_blank','noopener');else location.assign(link.href);});}})();
