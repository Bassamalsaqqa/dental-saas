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
    // Each task keeps its original, independent form. Without JS all tasks
    // stay available, and switching between them never resets draft fields.
    function groupTasks(section, panels, preferred) {
        if (panels.length < 2) return;
        const choices = document.createElement('div');
        choices.className = 'clinic-tasks';
        choices.setAttribute('role', 'group');
        choices.setAttribute('aria-label', section.querySelector('h2').textContent.trim());
        function activate(task) {
            panels.forEach((panel, i) => {
                panel.hidden = task !== panel;
                choices.children[i].setAttribute('aria-pressed', String(task === panel));
            });
        }
        panels.forEach((panel, i) => {
            const button = document.createElement('button');
            panel.id = section.id + '-task-' + i;
            panel.dataset.clinicTask = '';
            button.type = 'button';
            button.className = 'button secondary';
            button.textContent = panel.querySelector('h3').textContent.trim();
            button.setAttribute('aria-controls', panel.id);
            button.addEventListener('click', () => activate(panel));
            choices.append(button);
        });
        section.querySelector(':scope > [data-clinic-task]').before(choices);
        const linked = () => panels.find(panel => panel.contains(fragment()));
        activate(preferred || linked() || panels[0]);
        window.addEventListener('hashchange', () => {
            const target = linked();
            if (target) activate(target);
        });
    }
    const term = document.getElementById('clinic-subscription');
    const operations = [...term.querySelectorAll(':scope > .clinic-advanced')];
    const retry = term.dataset.retry === 'dates' ? 'update-dates' : term.dataset.retry;
    groupTasks(term, operations, operations.find(panel => retry &&
        [...panel.querySelectorAll('form')].some(form => form.action.endsWith('/' + retry))));
    const messaging = document.getElementById('clinic-whatsapp');
    const actions = [...messaging.querySelectorAll(':scope > .clinic-sender, :scope > form')];
    const policy = actions.find(panel => panel.matches('form[action$="/policy"]'));
    if (policy) actions.unshift(actions.splice(actions.indexOf(policy), 1)[0]);
    groupTasks(messaging, actions);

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
