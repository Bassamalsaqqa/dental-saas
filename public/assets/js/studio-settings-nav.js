/* The same native link list works without script in both workspaces. */
(() => {
    'use strict';
    const current = document.querySelector('.settings-navigation [aria-current="page"]');
    const menu = document.getElementById('settings-menu');
    const sections = document.getElementById('settings-sections');
    if (menu && sections) {
        const mobile = window.matchMedia('(max-width: 850px)');
        const toggle = open => {
            sections.hidden = !open;
            menu.setAttribute('aria-expanded', String(open));
        };
        const arrange = () => {
            const focused = menu === document.activeElement;
            menu.hidden = !mobile.matches;
            toggle(!mobile.matches || sections.contains(document.activeElement));
            if (focused && menu.hidden) current?.focus();
        };
        menu.addEventListener('click', () => toggle(sections.hidden));
        sections.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || menu.hidden) return;
            event.preventDefault();
            toggle(false);
            menu.focus();
        });
        mobile.addEventListener('change', arrange);
        arrange();
    }
    current?.addEventListener('click', event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
        if (current.href !== location.href && current.closest('.platform-settings-layout')) return;
        event.preventDefault();
        if (menu && !menu.hidden) {
            menu.click();
            menu.focus();
        }
    });
})();
