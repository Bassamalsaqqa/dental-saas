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
    let position = history.state?.doctorPosition ?? 0;
    history.replaceState({...history.state, doctorPosition: position}, '', location.href);
    let restoreDelta = 0;
    initial = null;

    function discardFinance() {
        const panel = panels.get('finance');
        panel?.remove();
        panels.delete('finance');
        if (current === panel) current = null;
        const dialog = document.getElementById('staff-payout-dialog');
        dialog?.close();
        dialog?.remove();
    }

    function reconcileFinance(doc) {
        const authorized = doc.querySelector('.doctor-tabs [data-section="finance"]');
        let link = links.find(item => item.dataset.section === 'finance');
        if (!authorized) {
            link?.remove();
            discardFinance();
            return;
        }
        if (!link) {
            link = authorized;
            links.push(link);
        }
        if (!link.isConnected) nav.insertBefore(link, nav.querySelector('[data-section="profile"]'));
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
        if (!traversing && location.href !== url.href) history.pushState({doctorPosition: ++position}, '', url);
        link.href = url.href;
        if (!focus) return;
        link.focus({preventScroll: true});
        link.scrollIntoView({block: 'nearest'});
    }

    async function visit(url, traversing = false) {
        if (document.getElementById('staff-payout-dialog')?.open) return;
        const first = url.href === initialURL;
        const tab = first ? initialTab : url.searchParams.get('tab');
        const page = first ? initialPage : url.searchParams.get('page') || '1';
        const link = links.find(item => item.dataset.section === tab);
        if (url.origin !== location.origin || url.pathname !== location.pathname) return;
        if (!link) {
            // A prior document may have had different tabs or a default URL.
            if (traversing) location.reload();
            return;
        }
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
                || !panel || doc.documentElement.lang !== document.documentElement.lang) throw Error();
            reconcileFinance(doc);
            if (panel.dataset.doctorPanel !== tab || panel.dataset.page !== page || !link.isConnected) throw Error();
            if (tab === 'finance') {
                const dialog = doc.getElementById('staff-payout-dialog');
                if (dialog) {
                    // Edit permission may have been granted since the shell loaded.
                    // Let the server supply the authorized settlement scripts.
                    if (!window.StudioFinanceTask || !window.StudioSettlement) {
                        if (traversing) location.reload();
                        else location.assign(url.href);
                        return;
                    }
                    nav.after(dialog);
                    dialog.dispatchEvent(new Event('studio:dialog-mounted', {bubbles: true}));
                }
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
            discardFinance();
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
    window.addEventListener('popstate', async event => {
        const destination = event.state?.doctorPosition;
        const dialog = document.getElementById('staff-payout-dialog');
        // Return to the payment entry before showing discard confirmation. Keep
        // both history directions intact if the shared task refuses to close.
        if (restoreDelta && destination === position) {
            const delta = restoreDelta;
            restoreDelta = 0;
            if (dialog?.open) await window.StudioFinanceTask?.requestClose(dialog.id);
            if (dialog?.isConnected && !dialog.open) history.go(delta);
            return;
        }
        if (dialog?.open) {
            const delta = destination - position;
            if (!Number.isInteger(delta) || !delta) return;
            restoreDelta = delta;
            history.go(-delta);
            return;
        }
        if (Number.isInteger(destination)) position = destination;
        visit(new URL(location.href), true);
    });
})();
