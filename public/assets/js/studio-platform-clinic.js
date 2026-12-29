(() => {
    'use strict';
    const name = document.getElementById('clinic-terminate-name');
    const dialog = document.getElementById('clinic-terminate');
    const button = dialog.querySelector('button[type=submit]');
    name.addEventListener('input', () => { button.disabled = name.value !== name.dataset.clinicName; });
    dialog.addEventListener('close', () => { name.value = ''; button.disabled = true; });

    // Keep the native fragment destinations usable without scripting. Only the
    // selected task is interactive, and switching tasks leaves form values intact.
    const links = [...document.querySelectorAll('.clinic-sections a')];
    const sections = links.map(link => document.getElementById(link.hash.slice(1)));
    const bar = document.querySelector('.clinic-sections');
    function show(section) {
        links.forEach((link, index) => {
            const current = sections[index] === section;
            sections[index].hidden = !current;
            if (current) link.setAttribute('aria-current', 'location');
            else link.removeAttribute('aria-current');
        });
    }
    const fragment = () => document.getElementById(location.hash.slice(1));
    function destination() {
        const target = fragment();
        if (!target) return null;
        if (target.closest('#clinic-terminate')) return document.getElementById('clinic-lifecycle');
        if (target.closest('dialog[id^=clinic-admin-]')) return document.getElementById('clinic-access');
        return sections.find(section => section.contains(target));
    }
    const notice = document.querySelector('.clinic-main [autofocus]');
    const recovery = bar.hasAttribute('data-status-error') ? document.getElementById('clinic-lifecycle')
        : sections.find(section => section.contains(notice));
    show(recovery || destination() || sections[0]);
    window.addEventListener('hashchange', () => {
        const target = destination();
        show(target || sections[0]);
        if (!target) return;
        const nested = fragment();
        if (nested !== target && target.contains(nested)) {
            nested.focus({preventScroll:true});
            nested.scrollIntoView({block:'nearest'});
            return;
        }
        if (!bar.contains(document.activeElement)) target.focus({preventScroll:true});
        if (bar.getBoundingClientRect().top < 0) bar.scrollIntoView({block:'start'});
    });
    bar.addEventListener('click', event => {
        const link = event.target.closest('a');
        if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (location.hash !== link.hash) history.pushState(null, '', link.hash);
        show(sections[links.indexOf(link)]);
        link.focus({preventScroll:true});
    });
    for (const row of document.querySelectorAll('[data-clinic-invoice]')) {
        row.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.target.closest('a,button,input,select,textarea') ||
                    window.getSelection()?.toString()) return;
            const link = row.querySelector('a[href]');
            if (!link) return;
            if (event.ctrlKey || event.metaKey) window.open(link.href, '_blank', 'noopener');
            else link.click();
        });
    }
})();
