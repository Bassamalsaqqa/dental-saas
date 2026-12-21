/* Side sheets keep the current form nodes, including entered values, between openings. */
(() => {
    'use strict';
    const stack = [];
    const background = new Map();
    const resolve = value => typeof value === 'string' ? document.getElementById(value) : value;
    const current = () => stack.at(-1)?.drawer;

    function syncBackground() {
        const active = current();
        document.documentElement.classList.toggle('app-drawer-lock', !!active);
        document.body.classList.toggle('app-drawer-lock', !!active);
        if (!active) {
            for (const [node, original] of background) node.inert = original;
            background.clear();
            return;
        }
        for (const node of document.body.children) {
            if (node.matches('script,style,link,dialog')) continue;
            if (!background.has(node)) background.set(node, node.inert);
            node.inert = node !== active || background.get(node);
        }
    }

    function controls(drawer) {
        return Array.from(drawer.querySelectorAll('a[href],button,input,select,textarea,summary,[tabindex]'))
            .filter(el => el.tabIndex >= 0 && !el.matches(':disabled') && !el.closest('[inert]')
                && el.getClientRects().length && getComputedStyle(el).visibility !== 'hidden');
    }

    function open(id, trigger = document.activeElement) {
        const drawer = resolve(id);
        if (!drawer?.classList.contains('app-drawer') || stack.some(item => item.drawer === drawer)) return;
        const menu = trigger?.closest('[popover]');
        const opener = menu ? document.querySelector('[popovertarget="' + CSS.escape(menu.id) + '"]') : trigger;
        if (menu?.matches(':popover-open')) menu.hidePopover();
        const entry = {drawer, opener};
        stack.push(entry);

        if (drawer.parentElement !== document.body) document.body.append(drawer);
        drawer.dir = document.documentElement.dir || document.body.dir || 'ltr';
        drawer.classList.toggle('app-drawer--rtl', drawer.dir === 'rtl');
        drawer.classList.toggle('app-drawer--ltr', drawer.dir !== 'rtl');
        drawer.setAttribute('aria-hidden', 'false');
        drawer.classList.remove('hidden');
        syncBackground();

        window.initAppSelects?.(drawer);
        window.initializeClinicDateInputs?.(drawer);
        window.initializeClinicTimeInputs?.(drawer);
        window.initContextualAppointmentForms?.(drawer);
        window.initContextualTreatmentForms?.(drawer);
        window.initContextualExaminationForms?.(drawer);
        window.initFinanceCalculators?.(drawer);

        // Do not schedule a delayed focus that can undo a user's first click or a rapid cancellation.
        drawer.classList.add('is-open', 'is-settled');
        const fields = controls(drawer);
        const first = fields.find(field => field.matches('[aria-invalid="true"]'))
            || fields.find(field => field.matches('input,select,textarea')) || fields[0];
        first?.focus();
    }

    function close(id) {
        const drawer = resolve(id);
        if (!drawer || current() !== drawer) return;
        const {opener} = stack.pop();
        drawer.classList.remove('is-open', 'is-settled');
        drawer.classList.add('hidden');
        syncBackground();
        const restore = opener?.getClientRects().length ? opener : opener?.closest('details')?.querySelector('summary');
        restore?.focus();
        drawer.setAttribute('aria-hidden', 'true');
    }

    const closeTop = () => close(current());
    document.addEventListener('click', event => {
        if (event.defaultPrevented) return;
        const opener = event.target.closest('[data-app-drawer-open]');
        const closer = event.target.closest('[data-app-drawer-close]');
        if (opener) {
            event.preventDefault();
            open(opener.dataset.appDrawerOpen, opener);
        } else if (closer) {
            event.preventDefault();
            close(closer.dataset.appDrawerClose);
        }
    });

    document.addEventListener('keydown', event => {
        const drawer = current();
        if (!drawer || event.defaultPrevented || event.isComposing || document.querySelector('dialog[open]')) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeTop();
        } else if (event.key === 'Tab') {
            const fields = controls(drawer);
            const first = fields[0], last = fields.at(-1);
            if (!fields.length || !drawer.contains(document.activeElement) ||
                document.activeElement === (event.shiftKey ? first : last)) {
                event.preventDefault();
                (event.shiftKey ? last : first)?.focus();
            }
        }
    });

    window.AppDrawer = {open, close, closeTop};
})();
