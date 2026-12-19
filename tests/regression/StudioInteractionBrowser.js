// Evaluate on preflight-verified synthetic loopback pages. Only navigates and opens controls.
// For statements use a fixture with ياسمين القدس outside the first 100 accounts.
// Re-evaluate on the destination to check that the stable selection survived navigation.
(async () => {
    if (!['127.0.0.1', 'localhost'].includes(location.hostname)) throw Error('Synthetic loopback only');
    const failures = [];
    const check = (ok, label) => { if (!ok) failures.push(label); };
    const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
    const visible = node => node?.checkVisibility({visibilityProperty:true, opacityProperty:true});
    const result = { path: location.pathname, locale: document.documentElement.lang, width: innerWidth, failures };
    switch (location.pathname.replace(/^\/patient\/\d+$/, '/patient').replace(/^\/users\/\d+$/, '/users/doctor')) {
        case '/finance/reports': {
            const tabs = [...document.querySelectorAll('.analysis-task-navigation a')];
            check(tabs.length === 3, 'report navigation');
            for (const tab of tabs.slice(1).concat(tabs[0])) {
                tab.scrollIntoView({block:'center', behavior:'instant'});
                tab.focus({preventScroll:true});
                const before = scrollY;
                tab.click();
                await wait(120);
                check(Math.abs(scrollY - Math.min(before, document.scrollingElement.scrollHeight - innerHeight)) < 2, 'tab scroll');
                check(document.activeElement === tab && tab.hasAttribute('aria-current') && !document.querySelector(tab.hash).hidden, 'active tab');
            }
            break;
        }
        case '/finance/statements': {
            const input = document.querySelector('#statement-account-search');
            const account = document.querySelector('#statement-account');
            if (account.value) {
                check(account.value === new URL(location.href).searchParams.get('account') && input.value.includes('ياسمين القدس'), 'selected identity');
                const kind = document.querySelector('#statement-kind');
                kind.value = 'supplier';
                kind.dispatchEvent(new Event('change', {bubbles:true}));
                input.dispatchEvent(new KeyboardEvent('keydown', {key:'Escape'}));
                check(!account.value && !document.querySelector('[data-statement-context],.analysis-period ~ *,#statement-currency'), 'stale account actions');
                break;
            }
            input.focus();
            const options = () => [...document.querySelectorAll('#statement-account-options [role=option]')];
            for (let i = 0; i < 40 && !options().length; i++) await wait(50);
            check(options().length > 0 && visible(options()[0]), 'browse accounts');
            const first = options()[0]?.textContent;
            input.dispatchEvent(new KeyboardEvent('keydown', {key:'PageDown', cancelable:true}));
            for (let i = 0; i < 40 && !options().length; i++) await wait(50);
            check(options().length && options()[0].textContent !== first, 'keyboard browse');
            input.value = 'ياسمين القدس';
            input.dispatchEvent(new Event('input', {bubbles:true}));
            for (let i = 0; i < 40 && !options().length; i++) await wait(50);
            check(options().length === 1 && options()[0].textContent.includes(input.value), 'Arabic full name');
            if (!failures.length) for (const key of ['ArrowDown','Enter']) {
                input.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles:true, cancelable:true}));
            }
            break;
        }
        case '/treatments':
        case '/prescription':
        case '/examinations': {
            if (location.pathname !== '/prescription') {
            const cell = document.querySelector('#clinical-table tbody .row-actions');
            const config = JSON.parse(document.getElementById('clinical-config').textContent);
            const state = cell?.closest('tr')?.cells[5]?.textContent.trim();
            const editable = config.can.edit && (config.kind !== 'examination'
                || ['draft', 'overdue_draft', 'ready_to_sign'].some(key => config.documentation[key] === state));
            const edit = 'a[href*="/edit"]';
            check(editable ? visible(cell?.querySelector(edit + ' svg')) : !cell?.querySelector(edit), 'row edit eligibility');
            const review = cell?.querySelector('button[type=button][data-studio-icon=more]');
            check(visible(review) && visible(review.querySelector('svg')), 'review icon');
            review?.click();
            const drawer = document.querySelector('#clinical-context[open]');
            check(visible(drawer) && !!drawer.querySelector('nav a[href]'), 'record details');
            check(!!drawer?.querySelector(edit) === editable, 'drawer edit eligibility');
            drawer?.close();
            }
            const create = document.querySelector('a.button.primary[href*="/create"]');
            create?.click();
            await wait(100);
            const dialog = document.querySelector('dialog[open]');
            const input = dialog?.querySelector('#treating_user_id-search');
            check(visible(input), 'quick-create treating doctor');
            if (input) {
                input.focus();
                input.value = 'Rana';
                input.dispatchEvent(new Event('input', {bubbles:true}));
                await wait(100);
                const option = dialog.querySelector('#treating_user_id-options [role=option]');
                check(visible(option) && option.innerText.includes('Rana'), 'search qualified doctors');
                option?.click();
                check(dialog.querySelector('[name=treating_user_id]')?.selectedOptions[0]?.text.includes('Rana'), 'doctor selection');
                dialog.close();
            }
            break;
        }
        case '/patient': {
            const tabs = [...document.querySelectorAll('[role=tablist] .tab-button')];
            check(tabs.length > 1 && tabs.every(visible) && !document.querySelector('[data-patient-group]'), 'single patient navigation');
            const deferred = document.querySelector('#finances-tab[data-deferred-ledger]');
            if (deferred) {
                deferred.click();
                result.destination = 'finances';
                break;
            }
            const switches = ['details-tab','finances-tab'];
            if (document.querySelector('#appointments-content[data-deferred-history]')) {
                check(document.querySelector('#appointments-content a')?.href.includes('tab=appointments'), 'appointment destination');
            } else {
                switches.unshift('appointments-tab');
            }
            for (const id of switches) {
                const tab = document.getElementById(id);
                tab.scrollIntoView({block:'center', behavior:'instant'});
                const top = scrollY;
                tab.click();
                await wait(80);
                check(tab.getAttribute('aria-selected') === 'true' && Math.abs(scrollY - Math.min(top, document.scrollingElement.scrollHeight-innerHeight)) < 2, 'patient switch ' + id);
            }
            const page = document.querySelector('#ledger-pages');
            const rows = [...document.querySelectorAll('[data-record-type=finances] tbody tr')];
            check(rows.length === 100 && !!page, 'first ledger page');
            const link = rows[0]?.querySelector('.patient-table-action');
            check(link && new URL(link.href).searchParams.get('return_to') === page?.dataset.ledgerReturn, 'ledger return');
            page?.querySelector('a:last-child')?.click();
            break;
        }
        case '/finance': {
            const action = document.querySelector('tbody button[data-money-review]');
            check(visible(action) && visible(action.querySelector('svg')), 'direct review and icon');
            action?.click();
            await wait(100);
            const dialog = document.querySelector('dialog[open]');
            check(visible(dialog), 'review opened');
            dialog?.close();
            break;
        }
        case '/settings': {
            check(!document.querySelector('#schedulingMode,[name=booking_chair_count],details') && visible(document.querySelector('#clinic-doctors')), 'single roster');
            check(visible(document.querySelector('#setting-room-name-new')), 'room name');
            const add = document.querySelector('a[href*="users/create?from=hours"]');
            check(visible(add), 'doctor shortcut');
            if (!failures.length) add.click();
            break;
        }
        case '/users/create': {
            const toggle = document.querySelector('[data-doctor-login]');
            const fields = [...document.querySelectorAll('[data-login-fields] input')];
            check(['doctors','hours'].includes(document.querySelector('[name=from]')?.value) && document.querySelector('[name=role]')?.value, 'doctor role and return');
            check(visible(toggle) && !toggle.checked && fields.length === 3 && fields.every(e=>e.disabled && !visible(e)), 'login optional');
            toggle?.click();
            check(fields.every(e=>visible(e) && !e.disabled && e.required), 'credential entry');
            toggle?.click();
            check(fields.every(e=>e.disabled && !visible(e)), 'no hidden credentials submitted');
            break;
        }
        case '/users/doctor': {
            const nav = document.querySelector('.doctor-tabs');
            check(visible(nav) && nav.querySelectorAll('[aria-current=page]').length === 1, 'doctor workspace');
            if (location.search.includes('tab=profile')) check(visible(document.querySelector('#doctor-first_name')), 'local doctor details');
            if (location.search.includes('tab=finance')) {
                const salary = document.querySelector('a[href*="category=salaries"]');
                check(visible(salary) && Number(new URL(salary.href).searchParams.get('employee_id'))>0, 'linked payroll');
                check(visible(document.querySelector('a[href*="kind=employee"]')), 'dated salary statement');
            }
            break;
        }
        default: throw Error('Use a supported workflow page');
    }
    return result;
})()
