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
    switch (location.pathname.replace(/^\/patient\/\d+$/, '/patient')) {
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
            check(visible(cell?.querySelector('a[href*="/edit"] svg')), 'direct edit icon');
            const review = cell?.querySelector('button');
            check(visible(review) && visible(review.querySelector('svg')), 'review icon');
            review?.click();
            const drawer = document.querySelector('#clinical-context[open]');
            check(visible(drawer) && !!drawer.querySelector('nav a[href]'), 'record details');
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
            for (const id of ['appointments-tab','details-tab','finances-tab']) {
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
        case '/users/create':
            check(document.querySelector('[name=from]')?.value === 'hours' && document.querySelector('[name=role]')?.value && !document.querySelector('input[name=password],input[name=email]'), 'doctor role and return');
            break;
        default: throw Error('Use a supported workflow page');
    }
    return result;
})()
