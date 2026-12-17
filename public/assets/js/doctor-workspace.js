// Keep authorization and pagination on the ordinary user detail route.
// Only this document owns mounted panels. History contains URLs, never form data.
(() => {
    'use strict';
    const nav = document.querySelector('.doctor-tabs');
    if (!nav) return;
    const links = [...nav.querySelectorAll('[data-section]')];
    const status = document.querySelector('[data-doctor-status]');
    const retry = document.querySelector('[data-doctor-retry]');
    let initial = document.querySelector('[data-doctor-panel]');
    const panels = new Map([[initial.dataset.doctorPanel, initial]]);
    const initialURL = location.href;
    const initialTab = initial.dataset.doctorPanel;
    const initialPage = initial.dataset.page;
    let current = initial;
    initial = null;

    function discardFinance(revoked = false) {
        const panel = panels.get('finance');
        panel?.remove();
        panels.delete('finance');
        if (current === panel) current = null;
        const dialog = document.getElementById('staff-payout-dialog');
        dialog?.close();
        dialog?.remove();
        if (revoked) nav.querySelector('[data-section="finance"]')?.remove();
    }
    let pending;

    function display(panel, link, url, traversing, focus) {
        if (current) current.hidden = true;
        current = panel;
        panel.hidden = false;
        for (const item of links) {
            item.classList.toggle('primary', item === link);
            item.classList.toggle('secondary', item !== link);
            if (item === link) item.setAttribute('aria-current', 'page');
            else item.removeAttribute('aria-current');
        }
        if (!traversing && location.href !== url.href) history.pushState(null, '', url);
        link.href = url.href;
        if (!focus) return;
        link.focus({preventScroll: true});
        link.scrollIntoView({block: 'nearest'});
    }

    async function visit(url, traversing = false) {
        const first = url.href === initialURL;
        const tab = first ? initialTab : url.searchParams.get('tab');
        const page = first ? initialPage : url.searchParams.get('page') || '1';
        const link = links.find(item => item.dataset.section === tab);
        if (!link || url.origin !== location.origin || url.pathname !== location.pathname) return;
        if (pending?.href === url.href && pending.traversing === traversing) return;
        pending?.controller.abort();
        pending = null;
        retry.hidden = status.hidden = true;
        const focused = document.activeElement;
        discardFinance();
        const mounted = panels.get(tab);
        if (mounted && (mounted.dataset.page === page || tab === 'profile')) {
            display(mounted, link, url, traversing, !traversing);
            return;
        }

        const controller = new AbortController();
        pending = {controller, href: url.href, traversing};
        status.textContent = status.dataset.loading;
        status.hidden = false;
        if (traversing && current) current.hidden = true;
        try {
            const response = await fetch(url, {signal: controller.signal, cache: 'no-store', redirect: 'error'});
            if (!response.ok) throw Error();
            const html = await response.text();
            if (controller.signal.aborted) return;
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const panel = doc.querySelector('[data-doctor-panel]');
            if (doc.querySelector('.doctor-tabs')?.dataset.doctorContext !== nav.dataset.doctorContext
                || panel?.dataset.doctorPanel !== tab || panel.dataset.page !== page
                || doc.documentElement.lang !== document.documentElement.lang) throw Error();
            if (!doc.querySelector('.doctor-tabs [data-section="finance"]')) {
                discardFinance(true);
                if (tab === 'finance') throw Error();
            }
            if (tab === 'finance') {
                if (!link.isConnected) nav.append(link);
                const dialog = doc.getElementById('staff-payout-dialog');
                if (dialog) nav.after(dialog);
            }
            const restoreFocus = !traversing && document.activeElement === focused;
            mounted?.remove();
            panels.set(tab, panel);
            retry.after(panel);
            panel.dispatchEvent(new Event('studio:doctor-panel', {bubbles: true}));
            status.hidden = true;
            display(panel, link, url, traversing, restoreFocus);
        } catch {
            if (controller.signal.aborted) return;
            discardFinance(true);
            status.textContent = status.dataset.error;
            retry.hidden = false;
            retry.onclick = () => visit(url, traversing);
        } finally {
            if (pending?.controller === controller) pending = null;
        }
    }

    document.addEventListener('click', event => {
        const anchor = event.target.closest('.doctor-tabs a, [data-doctor-page]');
        if (!anchor || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey
            || event.altKey || event.shiftKey || anchor.target || anchor.origin !== location.origin
            || anchor.pathname !== location.pathname) return;
        event.preventDefault();
        visit(new URL(anchor.href));
    });
    window.addEventListener('pagehide', () => {
        pending?.controller.abort();
        pending = null;
        discardFinance();
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) visit(new URL(location.href), true);
    });
    window.addEventListener('popstate', () => visit(new URL(location.href), true));
})();
