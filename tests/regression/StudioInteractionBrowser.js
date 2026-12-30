// Evaluate on a fresh, preflight-verified synthetic loopback page. Never save a form.
// For another fixture replace the final () with ({doctorName:'ليلى ناجي', patientName:'كريم سعيد'}).
// Hours expects an editor with users.create. Set canEditHours or canCreateUsers to false for restricted fixtures.
// Use a unique patient outside the first 100 accounts and a ledger with over 100 entries.
// Re-evaluate with the same names after each navigation, through ledger page 2 / selected statement.
(async ({doctorName = 'Rana', patientName = 'ياسمين القدس', canEditHours = true, canCreateUsers = true} = {}) => {
    if (!['127.0.0.1', 'localhost'].includes(location.hostname)) throw Error('Synthetic loopback only');
    if (![doctorName, patientName].every(name => typeof name === 'string' && name.trim() && name.length <= 100)) {
        throw Error('Use nonempty synthetic names of up to 100 characters');
    }
    const failures = [];
    const check = (ok, label) => { if (!ok) failures.push(label); return !!ok; };
    const visible = node => node?.checkVisibility({visibilityProperty:true, opacityProperty:true});
    const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
    async function until(ready, label) {
        const deadline = performance.now() + 12000;
        do {
            if (ready()) return true;
            await frame();
        } while (performance.now() < deadline);
        return check(false, label);
    }
    const result = { path: location.pathname, locale: document.documentElement.lang, width: innerWidth, failures };
    const params = new URL(location.href).searchParams;
    const byId = id => document.getElementById(id);
    const localLink = (link, path) => link?.origin === location.origin && link.pathname === path;
    const key = (input, key) => input.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles:true, cancelable:true}));
    async function closeDialog(dialog, opener, dirty = false) {
        const close = dialog.querySelector('button[data-native-close], button[data-close]');
        if (!check(visible(close) && (close.type === 'button' || !close.form), 'dialog close control')) return;
        close.click();
        const discard = dialog.querySelector('button[type=button][data-native-confirm-discard]');
        if (dirty) check(dialog.open && visible(discard), 'confirm changed doctor before discard');
        if (dialog.open && visible(discard)) discard.click();
        await until(() => !dialog.open && document.activeElement === opener, 'close and return focus from ' + dialog.id);
    }
    if (!await until(() => document.readyState === 'complete', 'page loaded')) return result;
    if (!check(!document.querySelector('dialog[open]'), 'start on a fresh page without open dialogs')) return result;

    const route = /^\/patient\/[1-9]\d*$/.test(location.pathname) ? 'patient'
        : /^\/users\/[1-9]\d*$/.test(location.pathname) ? 'doctor' : location.pathname;
    switch (route) {
        case '/finance/reports': {
            const tabs = [...document.querySelectorAll('.analysis-task-navigation a[data-analysis-target]')];
            if (!check(tabs.length === 3, 'report navigation')) break;
            for (const tab of tabs.slice(1).concat(tabs[0])) {
                tab.scrollIntoView({block:'center', behavior:'instant'});
                tab.focus({preventScroll:true});
                const before = scrollY;
                tab.click();
                await frame();
                check(Math.abs(scrollY - Math.min(before, document.scrollingElement.scrollHeight - innerHeight)) < 2, 'tab scroll');
                const panel = byId(tab.hash.slice(1));
                check(document.activeElement === tab && tab.hasAttribute('aria-current') && visible(panel) && !panel.hidden, 'active tab');
                check(new URL(document.querySelector('.analysis-period').action).hash === tab.hash, 'date changes keep active analysis');
            }
            break;
        }
        case '/finance/statements': {
            const account = byId('statement-account');
            const kind = byId('statement-kind');
            if (!check(kind?.value === 'patient' && account?.form?.matches('.statement-filters') && account.form.method === 'get'
                && new URL(account.form.action).origin === location.origin
                && new URL(account.form.action).pathname === location.pathname, 'use the patient statement directory')) break;
            if (!await until(() => visible(byId('statement-account-search')), 'statement picker ready')) break;
            const input = byId('statement-account-search');
            const matchesPatient = text => text.split(' · ')[0] === patientName;
            if (params.get('account') || account.value) {
                check(/^[1-9]\d*$/.test(account.value) && account.value === params.get('account')
                    && input.value === account.selectedOptions[0]?.text && matchesPatient(input.value), 'selected identity');
                check(visible(document.querySelector('[data-statement-context]')), 'selected account actions');
                kind.value = 'supplier';
                kind.dispatchEvent(new Event('change', {bubbles:true}));
                key(input, 'Escape');
                check(kind.value === 'supplier' && !account.value && !input.value
                    && !document.querySelector('[data-statement-context],.analysis-period ~ *,#statement-currency'), 'stale account actions');
                break;
            }
            input.focus();
            if (input.getAttribute('aria-expanded') !== 'true') input.click();
            const options = () => [...document.querySelectorAll('#statement-account-options [role=option]')];
            if (!await until(() => visible(options()[0]), 'browse accounts')) break;
            const first = options()[0];
            key(input, 'PageDown');
            if (!await until(() => !first.isConnected && visible(options()[0])
                && options()[0].textContent !== first.textContent, 'keyboard browse')) break;
            const previous = options()[0];
            input.value = patientName;
            input.dispatchEvent(new Event('input', {bubbles:true}));
            if (!await until(() => !previous.isConnected && visible(options()[0]), 'patient lookup results')) break;
            const [choice] = options();
            if (!check(options().length === 1 && matchesPatient(choice.textContent), 'Arabic full name')) break;
            key(input, 'ArrowDown');
            if (!check(input.getAttribute('aria-activedescendant') === choice.id, 'highlight matching account')) break;
            key(input, 'Enter');
            check(/^[1-9]\d*$/.test(account.value) && input.value === choice.textContent
                && account.selectedOptions[0]?.text === input.value, 'selected identity');
            result.destination = 'selected statement';
            break;
        }
        case '/treatments':
        case '/prescription':
        case '/prescriptions':
        case '/examinations': {
            const kind = location.pathname.replace(/^\//, '').replace(/s$/, '');
            const rx = kind === 'prescription';
            if (rx) {
                await until(() => visible(document.querySelector('table[data-rx-source] tbody tr .care-actions')), 'prescription rows');
            } else {
                const config = JSON.parse(byId('clinical-config')?.textContent || 'null');
                if (!check(config?.kind === kind, 'clinical registry type')) break;
                const rowActions = () => document.querySelector('#clinical-table tbody tr[data-record-href] .row-actions');
                if (await until(() => byId('clinical-loading')?.hidden && visible(rowActions()), 'clinical rows')) {
                    const cell = rowActions();
                    const state = cell.closest('tr').cells[5]?.textContent.trim();
                    const editable = config.can.edit && (kind !== 'examination'
                        || ['draft', 'overdue_draft', 'ready_to_sign'].some(key => config.documentation[key] === state));
                    const edit = 'a[href*="/edit"]';
                    if (editable) await until(() => visible(cell.querySelector(edit + ' svg')), 'row edit eligibility');
                    else check(!cell.querySelector(edit), 'row edit eligibility');
                    const review = cell.querySelector('button[type=button][data-studio-icon=more]');
                    if (await until(() => visible(review) && visible(review.querySelector('svg')), 'review icon')) {
                        review.focus();
                        review.click();
                        const drawer = byId('clinical-context');
                        if (check(drawer?.open && visible(drawer) && drawer.querySelector('nav a[href]'), 'record details')) {
                            check(!!drawer.querySelector(edit) === editable, 'drawer edit eligibility');
                        }
                        if (drawer?.open) await closeDialog(drawer, review);
                    }
                }
            }
            const dialog = byId(kind + '-create-dialog');
            const create = document.querySelector(rx
                ? '#main .registration-heading a[data-native-create="prescription-create-dialog"]'
                : '#clinical-registry > .record-heading .records-actions a.button.primary');
            if (!check(visible(create) && localLink(create, '/' + kind + '/create') && dialog
                && (!create.dataset.nativeCreate || create.dataset.nativeCreate === dialog.id)
                && dialog.dataset.openOnLoad !== 'true' && !document.querySelector('dialog[open]'), 'fresh registry quick-create')) break;
            if (!await until(() => dialog.dataset.createBound === 'true', 'quick-create dialog bound')) break;
            create.focus();
            create.click();
            const doctor = dialog.querySelector('select[name=treating_user_id]');
            if (await until(() => dialog.open && doctor?.dataset.pickerBound === 'true'
                && visible(dialog.querySelector('#treating_user_id-search')), 'quick-create treating doctor')) {
                const input = dialog.querySelector('#treating_user_id-search');
                const initial = doctor.value;
                input.focus();
                input.value = doctorName;
                input.dispatchEvent(new Event('input', {bubbles:true}));
                const choices = () => [...dialog.querySelectorAll('#treating_user_id-options [role=option]')];
                const matches = [...doctor.options].filter(option => option.value && !option.disabled && option.text.includes(doctorName));
                if (check(matches.length === 1, 'unique qualified doctor') && await until(() => {
                    const options = choices();
                    return options.length === 1 && visible(options[0]) && options[0].textContent === matches[0].text;
                }, 'search qualified doctors')) {
                    choices()[0].click();
                    check(/^[1-9]\d*$/.test(doctor.value) && doctor.selectedOptions[0] === matches[0]
                        && doctor.value === matches[0].value && input.value === matches[0].text, 'doctor selection');
                }
                await closeDialog(dialog, create, doctor.value !== initial);
                check(doctor.value === initial, 'discard restores treating doctor');
            } else if (dialog.open) await closeDialog(dialog, create);
            break;
        }
        case 'patient': {
            const tabs = [...document.querySelectorAll('.patient-workspace [role=tablist] .tab-button')];
            const section = byId('patient-section');
            const compact = matchMedia('(max-width: 704px)').matches;
            const switchTo = tab => {
                if (!compact) return tab.click();
                section.value = tab.dataset.patientTab;
                section.dispatchEvent(new Event('change', {bubbles:true}));
            };
            if (!check(tabs.length > 1 && !document.querySelector('[data-patient-group]')
                && (compact ? visible(section) && tabs.every(tab => !visible(tab)
                    && [...section.options].some(option => option.value === tab.dataset.patientTab))
                    : !visible(section) && tabs.every(visible)), 'single patient navigation')) break;
            const deferred = document.querySelector('#finances-tab[data-deferred-ledger]');
            if (deferred) {
                if (!check(params.get('tab') !== 'finances', 'ledger loaded after navigation')) break;
                switchTo(deferred);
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
                const tab = byId(id);
                const control = compact ? section : tab;
                if (!check(tab && visible(control), 'patient tab ' + id)) break;
                control.scrollIntoView({block:'center', behavior:'instant'});
                control.focus({preventScroll:true});
                const top = scrollY;
                switchTo(tab);
                await frame();
                check(tab.getAttribute('aria-selected') === 'true' && document.activeElement === control
                    && visible(byId(tab.dataset.patientTab + '-content'))
                    && (!compact || section.value === tab.dataset.patientTab)
                    && Math.abs(scrollY - Math.min(top, document.scrollingElement.scrollHeight-innerHeight)) < 2, 'patient switch ' + id);
            }
            const page = byId('ledger-pages');
            const rows = [...document.querySelectorAll('[data-record-type=finances] tbody tr.patient-record-row')];
            const number = Number(params.get('ledger_page') || 1);
            const pageLink = target => [...(page?.querySelectorAll('a[href]') || [])].find(link => {
                const query = new URL(link.href).searchParams;
                return localLink(link, location.pathname) && query.get('tab') === 'finances'
                    && query.get('ledger_page') === String(target);
            });
            const total = Number(page?.querySelector('output')?.textContent.split(' / ')[1]);
            if (number === 1) {
                check(rows.length === 100 && visible(page) && visible(pageLink(2)), 'first ledger page');
            } else {
                const offset = (number - 1) * 100;
                check(rows.length > 0 && rows.length === Math.min(100, total - offset)
                    && visible(pageLink(number - 1)) && page.querySelector('output').textContent ===
                    `${offset + 1}–${offset + rows.length} / ${total}`, 'ledger continuation page');
            }
            const link = rows[0]?.querySelector('.patient-table-action');
            const back = new URL(page?.dataset.ledgerReturn || '', location.origin);
            check(link && back.pathname === location.pathname && back.searchParams.get('tab') === 'finances'
                && back.searchParams.get('ledger_page') === String(number)
                && new URL(link.href).searchParams.get('return_to') === page?.dataset.ledgerReturn, 'ledger return');
            if (number === 1 && !failures.length) {
                result.destination = 'ledger page 2';
                pageLink(2).click();
            }
            break;
        }
        case '/finance': {
            const review = () => document.querySelector('#money-rows tr[data-review-key] button[type=button][data-money-review][data-studio-icon=eye]');
            if (!await until(() => visible(review()) && visible(review().querySelector('svg')), 'direct review and icon')) break;
            const action = review();
            action.focus();
            action.click();
            const dialog = byId('money-record-drawer');
            if (await until(() => dialog?.open && visible(dialog), 'review opened')) await closeDialog(dialog, action);
            break;
        }
        case '/settings': {
            if (params.get('tab') !== 'hours') break;
            const hours = document.querySelector('.settings-workspace');
            const rooms = hours?.querySelector('#treatment-rooms');
            if (!check(visible(rooms), 'treatment rooms')) break;
            const resume = params.has('resume_booking');
            if (resume && !check(visible(rooms.querySelector('a[href*="/appointment/create?resume_booking="]')), 'booking return')) break;
            const schedule = 'form[action$="/settings/save-schedule"]';
            const scheduleForms = hours.querySelectorAll('form[action*="/settings/"][action*="schedule"]');
            if (!canEditHours || !canCreateUsers || resume) {
                check(!hours.querySelector('a[href*="users/create"]'), 'doctor shortcut restricted');
            }
            if (resume && canEditHours) {
                check(!scheduleForms.length && !hours.querySelector('#clinic-doctors,.settings-hours-fields,.settings-days'), 'rooms only');
            } else {
                const save = hours.querySelector(`${schedule} button[type=submit]`);
                const rosters = hours.querySelectorAll('#clinic-doctors');
                const roster = rosters[0];
                const list = roster?.querySelector(':scope > .schedule-shortcuts');
                const preferences = '#clinic-doctors > details:has(input[name=room_action][value=preference])';
                check(rosters.length === 1 && visible(roster) && visible(roster.querySelector(':scope > h2'))
                    && list && [...list.children].every(visible)
                    && !hours.querySelector(`#schedulingMode,[name=booking_chair_count],details:not(${preferences})`), 'single roster');
                if (!check(visible(save) && save.disabled === !canEditHours, 'hours save')) break;
                if (!canEditHours) {
                    // The view keeps disabled room names and a single schedule form with disabled Save.
                    check(!hours.querySelector('details,[name=room_action],#treatment-rooms button,[name=room_name]:enabled')
                        && !hours.querySelector('#setting-room-name-new,a[href$="#setting-room-name-new"]'), 'read-only rooms');
                    check(hours.querySelectorAll(schedule + ' input[type=time]:disabled').length === 2
                        && hours.querySelector(schedule + ' select[name=appointment_duration]:disabled')
                        && hours.querySelectorAll(schedule + ' .settings-days input[type=checkbox]:disabled').length === 7,
                        'read-only time, duration and weekday controls');
                    check(scheduleForms.length === 1
                        && !hours.querySelector(`${schedule} :is(button,input[type=submit]):enabled`), 'read-only schedule');
                    break;
                }
            }
            // Booking resumes show rooms alone. A status replaces creation for missing schema or a ready booking.
            if (!visible(rooms.querySelector(':scope > p.settings-warning[role=status]'))
                && !(resume && visible(rooms.querySelector(':scope > p[role=status]')))) {
                check(visible(rooms.querySelector('input#setting-room-name-new[name=room_name]:enabled')), 'room name');
            }
            if (resume || !canCreateUsers) break;
            const add = hours.querySelector('nav.schedule-shortcuts a[href$="/users/create?from=hours"]');
            check(visible(add) && localLink(add, '/users/create'), 'doctor shortcut');
            if (!failures.length) add.click();
            break;
        }
        case '/users/create': {
            const form = document.querySelector('form[data-doctor-create]');
            const toggle = form?.querySelector('[data-doctor-login]');
            const fields = [...(form?.querySelectorAll('[data-login-fields] input') || [])];
            check(['doctors','hours'].includes(form?.elements.namedItem('from')?.value) && form.elements.namedItem('role')?.value, 'doctor role and return');
            check(visible(toggle) && !toggle.checked && fields.length === 3 && fields.every(e=>e.disabled && !visible(e)), 'login optional');
            toggle?.click();
            check(fields.every(e=>visible(e) && !e.disabled && e.required), 'credential entry');
            toggle?.click();
            check(fields.every(e=>e.disabled && !visible(e)), 'no hidden credentials submitted');
            break;
        }
        case 'doctor': {
            const nav = document.querySelector('.doctor-tabs');
            check(visible(nav) && nav.querySelectorAll('[aria-current=page]').length === 1, 'doctor workspace');
            if (params.get('tab') === 'profile') check(visible(byId('doctor-first_name')), 'local doctor details');
            if (params.get('tab') === 'finance') {
                const salary = document.querySelector('a[href*="category=salaries"]');
                check(visible(salary) && Number(new URL(salary.href).searchParams.get('employee_id'))>0, 'linked payroll');
                check(visible(document.querySelector('a[href*="kind=employee"]')), 'dated salary statement');
            }
            break;
        }
        default: throw Error('Unsupported Studio interaction workflow: ' + location.pathname);
    }
    return result;
})()
