// Evaluate in a signed-in, populated synthetic Studio page after requests settle.
// Read-only. Return fixed rule names and aggregate measurements, never field or record data.
// To catch redirects to a different signed-in page, pass the requested path and query in the final ().
// For visit details pass synthetic fixture state as argument two, e.g. {stage:'arrived',can_edit:true,chair_state:'busy'}.
// Clinic details need independent stored_status, subscription_state, renew_today, bounded,
// UTC start_at/end_at (SQL timestamps or null), grace_days, grace_until (UTC minute in grace), optional retry_operation.
// Omit chair_state for a visit without assignment. Include can_skip_reception, requires_examination and
// requires_override from the independent completion assessment for in_chair and checkout.
// Never infer permission to skip reception from the action being tested.
((expectedPath, completion) => {
    if (!['127.0.0.1', 'localhost'].includes(location.hostname)) throw Error('Synthetic loopback only');
    const all = (selector, root = document) => Array.from(root.querySelectorAll(selector));
    const failures = [];
    const check = (condition, rule) => { if (!condition) failures.push(rule); };
    const visible = node => node.checkVisibility({visibilityProperty:true, opacityProperty:true});
    const shown = node => {
        if (!node || !visible(node) || node.closest('[hidden],[inert],[aria-hidden=true]')) return false;
        const box = node.getBoundingClientRect();
        return box.width > 1 && box.height > 1 && box.left >= -1 && box.right <= innerWidth + 1;
    };
    const usable = node => shown(node) && node.tabIndex >= 0 && !node.closest(':disabled,[aria-disabled=true]');
    const direct = node => usable(node) && !node.closest('details');
    const exposed = node => shown(node) && !node.closest('details');
    const directControls = (root, selectors) => selectors.every(selector => direct(root?.querySelector(selector)));
    const locale = document.documentElement.lang;
    const params = new URLSearchParams(location.search);
    const passwordChange = location.pathname === '/auth/change-password';
    const receiptCopy = /^\/finance\/[1-9]\d*\/invoice$/.test(location.pathname) && params.has('receipt');
    const usagePrint = /^\/inventory\/usage-print\/([1-9]\d*)$/.exec(location.pathname);
    const navigation = performance.getEntriesByType('navigation')[0];
    if (expectedPath !== undefined) {
        check(!navigation?.redirectCount && location.pathname + location.search === expectedPath, 'requested page');
    }
    if (passwordChange || receiptCopy || usagePrint) {
        check(!navigation?.redirectCount && ['en','ar'].includes(locale)
            && document.documentElement.dir === (locale === 'ar' ? 'rtl' : 'ltr')
            && !document.querySelector('[role=alert],[aria-invalid=true]'), 'direct localized page without errors');
    }
    check((navigation?.responseStatus ?? 0) < 400 && !document.querySelector('main.status-workspace,#login-title'),
        'successful page response');
    if (passwordChange) {
        const workspace = document.querySelector('main#access-main > .access-workspace');
        const heading = workspace?.querySelector('header > h2');
        const title = locale === 'ar' ? 'تغيير كلمة المرور' : 'Change Password';
        const form = workspace?.querySelector('form[data-access-password][action]');
        const submit = form?.querySelector('button[type=submit]:not([formaction])');
        const back = workspace?.querySelector('a.access-back[href]');
        check(exposed(heading) && heading.textContent.trim() === title && form?.method === 'post'
            && form.action === location.origin + location.pathname && form.querySelector('input[type=hidden][name=user_id]')
            && !document.querySelector('input[name=identity]'), 'signed-in page');
        for (const name of ['old','new','new_confirm']) {
            const input = form?.querySelector('input[type=password][required]#' + name + '[name=' + name + ']');
            const label = input?.labels?.[0];
            check(direct(input) && input.form === form && !input.readOnly
                && input.autocomplete === (name === 'old' ? 'current-password' : 'new-password')
                && exposed(label) && label.textContent.trim(), 'direct labeled password fields');
        }
        check(direct(submit) && submit.form === form && submit.textContent.trim() === title
            && direct(back) && back.href === location.origin + '/dashboard', 'direct password change and return');
    } else if (receiptCopy) {
        const ar = locale === 'ar';
        const receipt = params.get('receipt');
        const heading = document.querySelector('body > header > h1');
        const reference = heading?.querySelector('bdi');
        const print = document.querySelector('body > header > button.print-download[type=button]');
        const sections = all('body > main > section');
        check(params.getAll('receipt').length === 1 && /^[1-9]\d*$/.test(receipt)
            && exposed(heading) && heading.firstChild?.textContent.trim() === (ar ? 'نسخة إيصال دفع' : 'Payment receipt · Copy')
            && exposed(reference) && reference.textContent.trim() && sections.length === 2, 'signed-in page');
        check(direct(print) && print.textContent.trim() === (ar ? 'طباعة / حفظ PDF' : 'Print / save PDF')
            && print.getAttribute('onclick') === 'window.print()' && !document.querySelector('form,input,select,textarea')
            && all('button').length === 1, 'passive receipt print');
        const receiptNumber = ar ? 'رقم الإيصال' : 'Receipt number';
        function receiptFields(section, title, labels) {
            const heading = section?.querySelector('h2');
            if (!exposed(heading) || heading.textContent.trim() !== title) return false;
            const terms = all('dl > div > dt', section);
            return labels.every(label => {
                const term = terms.find(node => node.textContent.trim() === label);
                const value = term?.parentElement.querySelector('dd > bdi');
                return exposed(term) && exposed(value) && value.textContent.trim()
                    && (label !== receiptNumber || value.textContent.trim() === '#' + receipt);
            });
        }
        check(receiptFields(sections[0], ar ? 'فاتورة إلى' : 'Bill To',
            ar ? ['المريض','رقم المريض'] : ['Patient','Patient ID']), 'receipt patient details');
        check(receiptFields(sections[1], ar ? 'دفعة' : 'Payment',
            ar ? [receiptNumber,'التاريخ','الطريقة','المبلغ الأصلي','المبلغ بالعملة الأساسية','المتبقي بعد هذه الدفعة']
                : [receiptNumber,'Date','Method','Original Amount','Amount Base','Balance after this payment']),
            'requested receipt and historical payment details');
    } else if (usagePrint) {
        const ar = locale === 'ar';
        const heading = document.querySelector('body > header > h1');
        const form = document.querySelector('body > .print-download > form[data-clinical-print]');
        const lines = all('main > section');
        check(exposed(heading) && heading.firstChild?.textContent.trim() === (ar ? 'استخدام المخزون' : 'Inventory Usage')
            && heading.querySelector('bdi')?.textContent.trim() === usagePrint[1], 'requested usage record');
        check(direct(form?.querySelector('button[type=submit]')) && form.method === 'post'
            && form.action === location.origin + location.pathname && form.target === '_blank'
            && form.querySelector('input[type=hidden][name=print_request]')?.value, 'explicit usage print');
        check(lines.length > 1 && lines[0].querySelector('h2')?.textContent.trim() === (ar ? 'سجل الاستخدام' : 'Usage History')
            && lines[0].querySelectorAll('dd bdi').length === 7
            && lines.slice(1).some(line => line.querySelectorAll('dd bdi').length === 3), 'usage summary and materials');
    } else {
        // Other print previews have their own contracts.
        check(document.querySelector('main') && location.pathname !== '/auth' && !location.pathname.includes('/auth/')
            && !document.querySelector('main#access-main,body > header > h1 > bdi'), 'signed-in page');
    }
    check(document.documentElement.scrollWidth <= innerWidth + 1, 'horizontal overflow');
    check((document.documentElement.lang === 'ar') === (document.documentElement.dir === 'rtl'), 'direction');

    // At ordinary text size allow line breaks between words. Enlarged text may also wrap within words.
    if (['en','ar'].includes(locale) && parseFloat(getComputedStyle(document.documentElement).fontSize) <= 16) {
        const range = document.createRange();
        for (const action of all('.staff-pagination :is(button,.button),.report-pagination :is(button,.button),'
            + '.delivery-filters .button,.finance-exam-search button,.fr-provider-cta :is(.button,button),.report-sort')) {
            if (!visible(action) || action.closest('[hidden],[aria-hidden=true],.sr-only')) continue;
            if (action.matches('.report-sort')) {
                const box = action.getBoundingClientRect();
                check(box.width >= 24 && box.height >= 24, 'report sort target size');
            }
            const walker = document.createTreeWalker(action, NodeFilter.SHOW_TEXT);
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                const parent = node.parentElement;
                if (parent.closest('svg,[hidden],[aria-hidden=true],.sr-only') || !visible(parent)) continue;
                for (const word of node.data.matchAll(/(?:\p{L}\p{M}*){4,}/gu)) {
                    range.setStart(node, word.index);
                    range.setEnd(node, word.index + word[0].length);
                    const lines = Array.from(range.getClientRects()).filter(rect => rect.width > 0);
                    check(lines.every(rect => Math.abs(rect.top - lines[0].top) < 10), 'split action word');
                }
            }
        }
    }

    // Check both edges (including RTL) and local clipping. Contained table scrolling is intentional.
    for (const region of all('#application,#studio-workspace,main.canvas,#studio-workspace > .toolbar,'
        + '.toolbar :is(.brand-row,.toolbar-actions,#studio-nav,.studio-nav-list)')) {
        check(shown(region) && region.scrollWidth <= region.clientWidth + 1, 'shell overflow');
    }
    for (const workspace of all('#studio-workspace')) {
        const toolbar = workspace.querySelector(':scope > .toolbar');
        check(toolbar, 'Studio toolbar');
        if (!toolbar) continue;
        const controls = all('.brand-row :is(a,button):not([data-sidebar-toggle][hidden]),.toolbar-actions :is(a,button),.studio-nav-list .nav-link', toolbar);
        check(direct(toolbar.querySelector('.language-switch')) && direct(toolbar.querySelector('.avatar')), 'toolbar access');
        for (const id of all('#platform-exit-target bdi[dir=ltr]', toolbar)) {
            const range = document.createRange();
            range.selectNodeContents(id);
            const lines = Array.from(range.getClientRects()).filter(rect => rect.width && rect.height);
            check(shown(id) && /^#[1-9]\d*$/.test(id.textContent.trim()) && lines.length
                && lines.every(rect => Math.abs(rect.top - lines[0].top) < 1), 'single-line platform exit clinic ID');
        }
        const boxes = [];
        for (const control of controls) {
            check(usable(control) && control.scrollWidth <= control.clientWidth + 1
                && control.scrollHeight <= control.clientHeight + 1, 'toolbar control');
            const rect = control.getBoundingClientRect();
            // Scrolled links are clipped by the sidebar, even when their DOM rect crosses the toolbar.
            const clip = control.closest('.navigation.sidebar')?.getBoundingClientRect();
            const box = clip ? {left:rect.left,right:rect.right,top:Math.max(rect.top,clip.top),
                bottom:Math.min(rect.bottom,clip.bottom)} : rect;
            check(!boxes.some(other => Math.min(other.right, box.right) - Math.max(other.left, box.left) > 1
                && Math.min(other.bottom, box.bottom) - Math.max(other.top, box.top) > 1), 'toolbar overlap');
            boxes.push(box);
        }
        const nav = toolbar.querySelector('#studio-nav');
        if (nav?.classList.contains('sidebar')) {
            const box = nav.getBoundingClientRect();
            const canvas = workspace.querySelector('main.canvas').getBoundingClientRect();
            const rtl = getComputedStyle(nav).direction === 'rtl';
            const bar = toolbar.querySelector('.brand').getBoundingClientRect();
            check(Math.abs(box.top - Math.max(0,bar.bottom,workspace.querySelector('[data-studio-impersonation]')?.getBoundingClientRect().bottom || 0)) <= 1 && Math.abs(box.bottom - innerHeight) <= 1
                && Math.abs(bar.width-box.width) <= 1 && Math.abs(bar.left-box.left) <= 1, 'sidebar below brand');
            check((nav.classList.contains('compact') ? box.width===84 : box.width>=202 && box.width<=260) && (rtl ? box.left >= canvas.right - 1 : box.right <= canvas.left + 1)
                && all('a.nav-link', nav).every(usable), 'sidebar clearance and access');
        } else if (nav && getComputedStyle(nav).position === 'fixed') {
            const shell = toolbar.closest('.with-dock');
            const box = nav.getBoundingClientRect();
            check(shell && box.top >= 0 && Math.abs(box.bottom - innerHeight) <= 1
                && parseFloat(getComputedStyle(shell).paddingBottom) + 1 >= box.height
                && parseFloat(getComputedStyle(document.documentElement).scrollPaddingBottom) + 1 >= box.height,
                'fixed dock clearance');
        }
    }

    for (const summary of all('details > summary')) {
        check(getComputedStyle(summary).listStyleType === 'none'
            && !['disclosure-open','disclosure-closed'].includes(getComputedStyle(summary, '::marker').content),
            'no disclosure triangle');
        for (const node of [summary, ...summary.querySelectorAll('span')]) {
            for (const part of ['::before', '::after']) {
                const icon = getComputedStyle(node, part);
                check(!/[▾▸▶◀▴▼◂◢►◄⯆]/u.test(icon.content)
                    && !(icon.transform !== 'none' && parseFloat(icon.borderRightWidth) > 0
                        && parseFloat(icon.borderBottomWidth) > 0), 'no generated disclosure arrows');
            }
        }
    }
    // Allow only the secondary content rendered by these clinic views. Even open details
    // must not contain a routine task or another disclosure. Custom report dates
    // become required only with the date editor open and both dates usable.
    const secondary = new Set();
    const interactive = 'form,input,select,textarea,button,a,details,[tabindex],[contenteditable],[onclick],[role]:not([role=status])';
    // A correction is the only exceptional action allowed inside this disclosure.
    const reviewPath = /^\/examination\/[1-9]\d*$/.test(location.pathname);
    const lockedPath = /^\/finance\/[1-9]\d*\/edit$/.test(location.pathname);
    const arLabel = (en, ar) => locale === 'ar' ? ar : en;
    const unsafeAction = '[onclick],[form],[formaction],[formmethod],[formnovalidate],[novalidate],[popovertarget],[contenteditable],[data-href],[target],[download]';
    function namedPanel(panel, text) {
        const summary = panel?.firstElementChild;
        return summary?.matches('summary:not([role],[aria-label],[aria-labelledby],[tabindex])')
            && shown(summary) && summary.tabIndex >= 0 && !summary.matches(':disabled')
            && !summary.closest('[aria-disabled=true]') && summary.textContent.trim() === text && summary.childElementCount === 0
            && parseFloat(getComputedStyle(summary).fontSize) > 0 && all('summary', panel).length === 1
            && !panel.matches(unsafeAction + ',[role],[tabindex]') && !panel.querySelector(unsafeAction);
    }
    if (location.pathname === '/finance') {
        const panels = all('main .money-overview > details#period.form-section');
        const panel = panels[0];
        const title = arLabel('Financial periods', 'الفترات المالية');
        const closed = title + arLabel(' · Closed through ', ' · مغلقة حتى ');
        const summary = panel?.firstElementChild?.textContent.trim() || '';
        const day = /^\d{4}-\d{2}-\d{2}$/;
        const through = summary.startsWith(closed) ? summary.slice(closed.length) : '';
        const controls = new Set();
        const actions = new Set();
        const periodForm = form => {
            const field = selector => form.querySelector(':scope > ' + selector);
            const hidden = name => field('input[type=hidden]:enabled[name="' + name + '"]');
            const csrf = hidden('csrf_test_name');
            const context = hidden('rendered_context');
            const change = hidden('change');
            const id = hidden('period_id');
            const last = hidden('last_close');
            const close = change?.value === 'close';
            const input = close ? field('.studio-date-field > input#close-day[type=date][name=through]')
                || field('input#close-day[type=date][name=through]') : field('input#reopen-why[type=text][name=reason]');
            const picker = close && field('.studio-date-field > #close-day + button.studio-date-trigger[type=button]:not([name])');
            const confirm = field('label > input[type=checkbox][name=confirmed][value="1"]');
            const submit = field('button[type=submit]:not([name])');
            const label = close ? arLabel('Close through','إغلاق حتى تاريخ') : arLabel('Reason for reopening','سبب إعادة الفتح');
            const confirmation = close
                ? arLabel('Block new entries and changes up to and including this date.', 'منع التسجيل والتعديل حتى هذا التاريخ شاملًا.')
                : arLabel('Allow entries and changes again for this period.', 'السماح بالتسجيل والتعديل في هذه الفترة مجددًا.');
            const action = close ? arLabel('Close period','إغلاق الفترة') : arLabel('Reopen the last period','إعادة فتح آخر فترة');
            if (!form.matches('form.form-field[method=post]') || form.action !== location.origin + '/finance/period'
                || !csrf || csrf.name !== document.querySelector('meta[name=csrf-name]')?.content
                || !/^[a-f0-9]{64}$/.test(csrf.value) || !/^[a-f0-9]{64}$/.test(context?.value)
                || !/^\d+$/.test(id?.value) || !/^\d+$/.test(last?.value) || (!!through !== (Number(id.value) > 0))
                || (!close && (change?.value !== 'reopen' || !through)) || actions.has(change.value)
                || !input?.required || input.readOnly || input.labels.length !== 1 || input.labels[0].textContent.trim() !== label
                || (close ? !day.test(input.max) : input.maxLength !== 250)
                || (picker && !picker.getAttribute('aria-label')?.endsWith(': ' + label))
                || !confirm?.required || confirm.checked || confirm.defaultChecked || confirm.parentElement.textContent.trim() !== confirmation
                || submit?.textContent.trim() !== action) return false;
            actions.add(change.value);
            for (const node of [form, csrf, context, change, id, last, input, picker, confirm, submit]) if (node) controls.add(node);
            return [input, picker, confirm, submit].filter(Boolean).every(node => node.form === form && node.tabIndex >= 0
                && !node.closest(':disabled,[inert],[hidden],[aria-hidden=true],[aria-disabled=true]') && (!panel.open || usable(node)));
        };
        if (panels.length === 1 && (summary === title || day.test(through)) && namedPanel(panel, summary)
            && all(':scope > form', panel).every(periodForm) && (through || actions.has('close'))
            && !panel.querySelector('[role]:not(p.form-notice[role=status]),[tabindex],[aria-required=true]')
            && all(interactive + ',[required]', panel).every(node => controls.has(node))) secondary.add(panel);
        check(all('main .money-task-choice').every(direct), 'direct finance tasks');
    }
    if (reviewPath) {
        const panels = all('main #clinical-review.clinical-note-governance > details');
        const panel = panels[0];
        const form = panel?.querySelector(':scope > form.clinical-note-form[data-prevent-repeat]');
        const csrf = form?.querySelector(':scope > input[type=hidden][name=csrf_test_name]:enabled');
        const revision = form?.querySelector(':scope > input[type=hidden][name=error_revision]:enabled');
        const confirm = form?.querySelector(':scope > label.clinical-attestation > input[type=checkbox][name=confirm_error][value="1"][required]:enabled');
        const submit = form?.querySelector(':scope > button[type=submit]:enabled');
        const link = form?.querySelector(':scope > a[href="#billing-review"]');
        const controls = [form, csrf, revision, confirm, submit, link];
        if (panels.length === 1 && namedPanel(panel, arLabel('Wrong patient file?', 'الفحص بملف مريض آخر؟'))
            && form?.method === 'post' && form.action === location.origin + location.pathname + '/clinical-note/entered-in-error'
            && csrf?.name === document.querySelector('meta[name=csrf-name]')?.content && /^[a-f0-9]{64}$/.test(csrf?.value)
            && /^[a-f0-9]{64}$/.test(revision?.value) && confirm && !confirm.defaultChecked && !confirm.checked
            && confirm.parentElement.textContent.trim() && submit?.textContent.trim() === arLabel('Mark as entered in error','تأكيد تسجيل الفحص بالخطأ')
            && (!link || (link.textContent.trim() && document.querySelector('main #billing-review')))
            && all(interactive + ',[required],[role]', panel).every(node => controls.includes(node))
            && [confirm, submit, link].filter(Boolean).every(node => node.tabIndex >= 0
                && !node.closest('[hidden],[inert],[aria-hidden=true],[aria-disabled=true]') && (!panel.open || usable(node)))) {
            secondary.add(panel);
        }
    }
    const invoicePanels = locked => [
        ['details', arLabel('Description · Optional details','الوصف · تفاصيل اختيارية'), [
            'textarea#entry-description[name=description]', 'input[type=search][data-exam-search]:not([name])',
            'button[type=button][data-exam-find]', 'select#examinationSelect[name=examination_id]',
            'button[type=button][data-exam-prev]', 'button[type=button][data-exam-next]',
            'textarea#entry-service_details[name=service_details]', 'textarea#entry-notes[name=notes]']],
        ['amount', arLabel('Discount and tax','الخصم والضريبة'), [
            ...(locked ? ['input#discountAmount[type=number][name=discount_amount]'] : [
                'select[name=discount_mode]', 'input#discountAmount[type=text][name=discount_amount]']), 'input#taxPercentage[type=number][name=tax_percentage]']],
    ];
    if (['/finance/create', '/finance/income/create'].includes(location.pathname)) {
        const forms = all('main .finance-entry-workspace form.finance-entry-form[data-finance-calc][data-studio-finance-entry]');
        const form = forms[0];
        const action = location.origin + '/finance/store' + (location.pathname === '/finance/income/create' ? '?origin=income' : '');
        const valid = forms.length === 1 && form.method === 'post' && form.action === action && !form.matches(unsafeAction);
        check(valid, 'finance creation form');
        if (valid) {
            const field = selector => form.querySelector(selector);
            const routine = selector => {
                const node = field(selector);
                return direct(node) && node.form === form && !node.matches(unsafeAction);
            };
            const type = field('#entry-type')?.value;
            const invoice = type === 'invoice';
            const receipt = field('[data-initial-receipt]');
            const collecting = invoice && receipt?.checked;
            const patient = field('select#patientSelect[name=patient_id]:enabled');
            const cancel = field(':scope > footer > a[data-form-cancel][href]');
            check(patient?.form === form && !patient.closest('details') && (direct(patient)
                || routine('.patient-picker-native > #patientSelect-search[role=combobox]')), 'direct patient picker');
            check(['select#entry-type[name=transaction_type]', 'select#entry-service[name=service_type]',
                'input#amountOriginal[name=amount_original]', 'select#currencySelect[name=currency]',
                'input#entry-transaction_date[name=transaction_date]', 'select#paymentMethod[name=payment_method]',
                'input#totalAmountLive[data-finance-total][readonly]', ':scope > footer > button[type=submit][data-entry-submit]',
                ...(invoice ? ['input#entry-due_date[name=due_date]'] : []),
                ...(invoice && receipt ? ['input[type=checkbox][name=initial_receipt]'] : []),
                ...(collecting ? ['input#initialPaymentAmount[name=initial_payment_amount]'] : []),
                ...(collecting || ['payment','adjustment'].includes(type) ? ['input#entry-paid_date[name=paid_date]'] : []),
            ].every(routine) && direct(cancel) && cancel.origin === location.origin && cancel.textContent.trim()
                && !cancel.matches(unsafeAction), 'direct transaction fields and actions');
            for (const [section, label, selectors] of invoicePanels(false)) {
                const panels = all('.finance-entry-section--' + section + ' > details.finance-entry-details', form);
                const panel = panels[0];
                const fields = panel ? all(interactive + ',[required],[aria-required=true]', panel)
                    .filter(node => !node.matches('p[data-discount-error][role=alert]')) : [];
                const matches = panels.length === 1 && namedPanel(panel, label)
                    && (!form.hasAttribute('data-recovered') || panel.open)
                    && fields.length === selectors.length && fields.every((node, i) => {
                        if (node.form !== form || !node.matches(selectors[i] + ':not([required],[aria-required=true],[role],[tabindex],[readonly])')) return false;
                        if (node.name === 'discount_mode' && !invoice) return node.hidden && node.disabled;
                        if (node.matches('[data-exam-prev],[data-exam-next]') && node.hidden) return true;
                        return node.tabIndex >= 0 && !node.closest(':disabled,[inert],[hidden],[aria-disabled=true],[aria-hidden=true]')
                            && (!panel.open || usable(node));
                    });
                check(matches, 'optional transaction ' + section);
                if (matches) secondary.add(panel);
            }
        }
    }
    const expenseCreate = location.pathname === '/finance/expenses/create';
    if (lockedPath || expenseCreate) {
        const attributes = expenseCreate ? '[data-finance-calc][data-studio-finance-entry]' : '[data-expense-edit][data-settlement-edit]';
        const expenses = all('main .finance-entry-workspace form.finance-entry-form' + attributes);
        if (expenseCreate) check(expenses.length === 1, 'expense creation form');
        if (expenses.length) {
            const expense = expenses[0];
            const notesOnly = !expenseCreate && expense.querySelector(':scope > input[type=hidden][name=expense_notes_only][value="1"]');
            const valid = expenses.length === 1 && expense.method === 'post' && !expense.matches(unsafeAction)
                && expense.action === location.origin + (expenseCreate ? '/finance/expenses/store' : location.pathname.replace(/edit$/, 'update'))
                && directControls(expense, ['textarea#entry-notes[name=notes]:not([readonly])', ':scope > footer > button[data-entry-submit][type=submit]']);
            check(valid, 'direct expense notes and save');
            if (notesOnly) {
                check(!expense.querySelector('[name=description],[name=service_details],[name=amount_original],[name=amount_paid]'),
                    'protected expense history');
            } else {
                const panels = all('.finance-entry-section--amount > details.finance-entry-details', expense);
                const panel = panels[0];
                const fields = panel ? all(interactive + ',[required],[aria-required=true]', panel) : [];
                const [, label, selectors] = invoicePanels(true)[1];
                const matches = valid && panels.length === 1 && namedPanel(panel, label)
                    && (panel.open || !expense.hasAttribute('data-recovered'))
                    && directControls(expense, ['textarea#entry-description[name=description]', 'input#amountOriginal[name=amount_original]'])
                    && fields.length === selectors.length && fields.every((node, i) => node.form === expense
                        && node.tabIndex >= 0 && !node.closest(':disabled,[inert],[hidden],[aria-disabled=true],[aria-hidden=true]')
                        && (panel.open ? usable(node) : /^0+(?:[.]0+)?$/.test(node.value))
                        && node.labels?.length === 1 && node.labels[0].textContent.trim() === (i === 0
                            ? arLabel('Discount Amount','قيمة الخصم') : arLabel('Tax Percentage','نسبة الضريبة'))
                        && node.matches(selectors[i] + '[min="0"][step="0.01"]:not([required],[aria-required=true],[readonly],[role],[tabindex])')
                        && (i === 0 || node.max === '100'));
                const services = all('.finance-entry-section--details > details.finance-entry-details', expense);
                const service = services[0];
                const controls = service ? all(interactive + ',[required],[aria-required=true]', service) : [];
                const field = controls[0];
                const serviceLabel = arLabel('Service Details', 'تفاصيل الخدمة');
                const serviceMatches = valid && services.length === 1 && namedPanel(service, serviceLabel)
                    && controls.length === 1 && field.form === expense
                    && field.matches('textarea#entry-service_details[name=service_details]:not([required],[aria-required=true],[readonly],[role],[tabindex])')
                    && field.labels?.length === 1 && field.labels[0].textContent.trim() === serviceLabel
                    && !field.closest(':disabled,[inert],[hidden],[aria-disabled=true],[aria-hidden=true]')
                    && (service.open ? usable(field) : !field.value && !expense.hasAttribute('data-recovered'));
                check(serviceMatches, 'optional expense service details');
                if (serviceMatches) secondary.add(service);
                check(matches, 'optional expense discount and tax');
                if (matches) secondary.add(panel);
            }
        }
    }
    if (lockedPath) {
        const locks = all('main form.finance-entry-form > fieldset.finance-entry-locked[disabled]');
        const lock = locks[0];
        const form = lock?.form;
        if (lock || document.querySelector('main #invoiceInternalNote')) {
            const note = form?.querySelector('textarea#invoiceInternalNote[name=internal_note]:not([readonly])');
            const save = form?.querySelector(':scope > footer > button[data-entry-submit][type=submit]');
            const valid = locks.length === 1 && form?.method === 'post'
                && form.action === location.origin + location.pathname.replace(/edit$/, 'update')
                && direct(note) && direct(save) && note.form === form && save.form === form
                && !save.matches(unsafeAction) && save.textContent.trim() === arLabel('Save internal note','حفظ الملاحظة الداخلية');
            check(valid, 'direct internal note and save');
            for (const [section, label, selectors] of invoicePanels(true)) {
                const panels = lock ? all('.finance-entry-section--' + section + ' > details.finance-entry-details', lock) : [];
                const panel = panels[0];
                const fields = panel ? all(interactive + ',[required]', panel) : [];
                const matches = valid && panels.length === 1 && namedPanel(panel, label)
                    && fields.length === selectors.length && fields.every((field, i) => field.form === form
                        && field.matches(selectors[i] + ':disabled:not([required],[role],[tabindex])'));
                check(matches, 'locked invoice ' + section);
                if (matches) secondary.add(panel);
            }
        }
    }
    function allowPanel(selector, permitted = [], repeated = null, {exact = false, requiredDates = []} = {}) {
        const panels = all(selector);
        if (panels.length !== 1) return;
        const panel = panels[0];
        const summary = panel.firstElementChild;
        check(summary?.matches('summary') && usable(summary) && all('summary', panel).length === 1
            && parseFloat(getComputedStyle(summary).fontSize) > 0
            && !summary.matches('[role],[aria-label],[aria-labelledby]')
            && Array.from(summary.childNodes).some(n => n.nodeType === Node.TEXT_NODE && /\p{L}/u.test(n.textContent)),
            'visible named keyboard summary');
        if (panel.querySelector('[aria-required=true],[aria-invalid=true],[formaction],[form],[onclick],[popovertarget]')) return;
        if (all('[required]', panel).some(node => !panel.open || !requiredDates.includes(node) || !usable(node))) return;
        const allowed = new Set([summary]);
        for (const rule of permitted) {
            const matches = all(rule, panel);
            if (matches.length > 1 || (exact && !matches.length)) return;
            if (matches.length) allowed.add(matches[0]);
        }
        if (repeated) for (const field of all(repeated, panel)) allowed.add(field);
        if (!all(interactive, panel).every(node => allowed.has(node))) return;
        secondary.add(panel);
        return true;
    }
    function exactPanel(selector, controls, rule, requiredDates = []) {
        check(allowPanel(selector, controls, null, {exact: true, requiredDates}), rule);
    }
    if (/^\/patient\/[1-9]\d*$/.test(location.pathname)) {
        const workspace = document.querySelector('main .patient-workspace');
        const tab = workspace?.querySelector('[role=tab][aria-selected=true]');
        const active = document.getElementById(tab?.getAttribute('aria-controls'));
        const chooser = workspace?.querySelector('#patient-section');
        const tabs = all('.patient-shell-nav [role=tab]', workspace);
        const compact = direct(chooser);
        check(tabs.filter(node => node.ariaSelected === 'true').length === 1 && shown(active)
            && (compact ? !shown(tab) && chooser.value === tab.dataset.patientTab
                && chooser.options.length === tabs.length
                && tabs.every((node, i) => chooser.options[i].value === node.dataset.patientTab
                    && chooser.options[i].text.trim() === node.textContent.trim().replace(/\s+/g, ' '))
                : direct(tab)), 'active patient section');
        // Only the separate file archive/restore review may be collapsed. Check
        // the exact same-patient endpoint, controls and empty reason default.
        const recovery = all('#details-content .patient-details-sidebar details.patient-compact-card', workspace);
        if (recovery.length === 1) {
            const panel = recovery[0];
            const summary = panel.firstElementChild;
            const form = panel.querySelector(':scope > form.patient-form-stack');
            const action = form?.elements.file_action?.value;
            const reason = form?.querySelector('select#archive-reason[name=archive_reason][required]');
            const allowed = new Set([summary]);
            if (form && new URL(form.action).origin === location.origin
                && new URL(form.action).pathname === location.pathname + '/update' && form.method === 'post'
                && form.elements.record_revision?.value && form.elements.rendered_context?.value
                && (action === 'restore' || (action === 'archive' && reason?.value === ''
                    && Array.from(reason.options, option => option.value).join(',') === ',duplicate,mistake'))) {
                allowed.add(form);
                for (const field of all(':scope > input[type=hidden]', form)) allowed.add(field);
                allowed.add(form.querySelector(':scope > button[type=submit]'));
                if (action === 'archive') allowed.add(reason);
            }
            if (summary?.matches('summary.button') && summary.textContent.trim()
                && (active?.id !== 'details-content' || usable(summary))
                && all(interactive, panel).every(node => allowed.has(node))) secondary.add(panel);
        }
        const finance = 'main .patient-workspace #finances-content ';
        for (const panel of all(finance + 'details:is(.ledger-payment-actions,.ledger-removed)')) {
            const removed = panel.matches('.patient-finance-workspace > .patient-form-stack > details.ledger-removed');
            const row = panel.closest('table[data-record-type=finances] > tbody > tr[data-ledger-row]');
            const settlement = /^settlement-([1-9]\d*)$/.exec(row?.dataset.ledgerRow);
            if (!removed && (!(settlement || /^finance-[1-9]\d*$/.test(row?.dataset.ledgerRow))
                || !panel.matches('.patient-table-actions > details.ledger-payment-actions')
                || !panel.parentElement.parentElement.matches('td,td > div.grid-cell:only-child'))) continue;
            const [summary, ...links] = panel.children;
            if (!summary?.matches('summary.patient-table-action') || !links.length
                || panel.matches('[onclick],[role],[tabindex],[contenteditable],[data-href]')
                || panel.querySelector('[onclick],[role],[form],[formaction],[popovertarget],[tabindex],[contenteditable],[data-href],[target],[download]')
                || all(interactive, panel).some(node => !links.includes(node))
                || (visible(panel) && !usable(summary))) continue;
            const label = settlement ? (locale === 'ar' ? 'خيارات إضافية' : 'More actions')
                : removed ? (locale === 'ar' ? 'الدفعات المحذوفة والمستبدلة' : 'Deleted and replaced payments')
                : (locale === 'ar' ? 'إجراءات أخرى للدفعة' : 'More payment actions');
            const count = links.filter(link => link.style.display !== 'none').length;
            if (summary.textContent.trim() !== label + (removed ? ' (' + count + ')' : '')
                || (removed ? !summary.matches(':has(> span[data-removed-count]:only-child)') : summary.children.length)) continue;
            const unique = new Set();
            if (links.every(link => {
                if (!link.matches('a.patient-table-action[href]') || !link.textContent.trim()
                    || (visible(panel) && panel.open && link.style.display !== 'none' && !usable(link))) return false;
                const url = new URL(link.href);
                if (url.origin !== location.origin || !/^\/finance\/[1-9]\d*$/.test(url.pathname)) return false;
                const key = removed ? link.dataset.removedRow : link.dataset.ledgerAction;
                if (!key || unique.has(key)) return false;
                unique.add(key);
                if (removed) return !link.hasAttribute('data-ledger-action') && link.hasAttribute('data-date')
                    && all('*',link).every(node => node.matches('bdi'))
                    && (key === 'finance-' + url.pathname.split('/').pop() ? url.hash === '#receipt-links'
                        : /^settlement-[1-9]\d*$/.test(key) && url.hash === '#receipt-' + key.slice(11))
                    && [...url.searchParams.keys()].every(name => name === 'return_to');
                if (settlement) {
                    const view = row.querySelector('a[data-ledger-action=view]');
                    return !link.children.length && ['refund','void'].includes(key)
                        && view && url.pathname === new URL(view.href).pathname && url.hash === '#receipt-' + settlement[1]
                        && url.searchParams.get('correct_receipt') === settlement[1] && url.searchParams.get('receipt_action') === key
                        && [...url.searchParams.keys()].every(name => ['return_to','correct_receipt','receipt_action'].includes(name));
                }
                return !link.children.length && ['move','release','transfer','refund','void'].includes(key)
                    && url.pathname === '/finance/' + row.dataset.ledgerRow.slice(8) && url.hash === '#receipt-links'
                    && url.searchParams.get('correct') === '1' && url.searchParams.get('receipt_action') === key
                    && [...url.searchParams.keys()].every(name => ['return_to','correct','receipt_action'].includes(name));
            })) secondary.add(panel);
        }
        if (tab && tab.id !== 'details-tab') {
            check(directControls(workspace.querySelector('#historyControls'), [
                'input#historySearch[type=search]', 'input#startDate[data-clinic-date]', 'input#endDate[data-clinic-date]',
                'button[data-patient-history-apply]', 'button[data-patient-history-clear]',
            ]), 'direct patient history filters');
            if (active) {
                if (['timeline','examinations','appointments','treatments'].includes(tab.dataset.patientTab)) {
                    check(direct(active.querySelector('nav[data-history-ref] a[href]:not([rel=next])')), 'latest patient history');
                }
                const links = all('nav[data-history-ref] a,#ledger-pages a,.money-trail a', active);
                check(links.every(link => direct(link) && link.matches('[href]:not([href="#"])')), 'direct patient history navigation');
                for (const row of all('tr[data-ledger-row]', active).filter(visible)) {
                    check(direct(row.querySelector('a[data-ledger-action=view][href]'))
                        && all('[data-ledger-action]', row).every(link => direct(link) || secondary.has(link.closest('details.ledger-payment-actions'))), 'direct patient ledger actions');
                }
            }
        }
        // Inactive tabs and filtered rows remain in the DOM. Check their content too.
        const settlementCell = 'table[data-record-type=finances] > tbody > tr[data-ledger-row^="settlement-"] > td';
        for (const panel of all(finance + 'details')) {
            const summary = panel.firstElementChild;
            if (!summary?.matches('summary') || summary.children.length || !summary.textContent.trim()
                || panel.children.length !== 2 || panel.querySelector(interactive)
                || panel.matches('[onclick],[tabindex],[role],[contenteditable],[data-href]')
                || panel.querySelector('[form],[formaction],[popovertarget],[data-href],[data-ledger-action]')
                || (visible(panel) && !usable(summary))) continue;
            const body = panel.lastElementChild;
            if (panel.matches('.patient-finance-workspace > .patient-form-stack > details')
                && summary.textContent.trim() === (locale === 'ar' ? 'تفاصيل الحساب' : 'Account details')
                && body.matches('dl.patient-statement') && body.children.length
                && all('*', body).every(node => node.matches('dl.patient-statement > div,div > dt,div > dd,dd > bdi'))
                && Array.from(body.children).every(item => item.matches('div:has(> dt:first-child + dd:last-child > bdi:only-child)'))) {
                secondary.add(panel);
            }
            if (panel.matches(':is(' + settlementCell + ',' + settlementCell + ' > div.grid-cell:only-child) > [id^=ledger-ref-] + details')
                && summary.textContent.trim() === (locale === 'ar' ? 'التفاصيل الفنية' : 'Technical Details')
                && body.matches('bdi[dir=ltr]') && !body.children.length && /^#[1-9]\d*$/.test(body.textContent)) {
                secondary.add(panel);
            }
        }
    }
    if (location.pathname === '/dashboard') {
        const selector = 'main aside.dashboard-rail-panel > :is([data-visit-dock],dialog#visit-sheet) > section.visit-focus[data-visit-pane]';
        const pane = document.querySelector(selector);
        check(!document.querySelector('main .visit-entry') || pane, 'dashboard visit pane');
        if (pane) {
            const selected = all('main .visit-entry[data-selected]');
            const row = selected[0];
            const active = !pane.hidden;
            const reviewed = active && row?.dataset.reviewRequired !== 'true';
            const actions = pane.querySelector(':scope > .visit-focus-links');
            const details = actions?.querySelector(':scope > a[data-details-link]');
            const edit = actions?.querySelector(':scope > a[data-edit-link]');
            const links = [details, edit].filter(Boolean);
            const dismiss = pane.querySelector(':scope > .visit-focus-identity > header > button[type=button][data-dismiss-visit]');
            const sheet = pane.parentElement.matches('dialog#visit-sheet');
            const tools = pane.querySelector(':scope > [data-visit-tools]');
            const routine = tools && all('button,a,input:not([type=hidden]),select,textarea',tools);
            const visitUrl = entry => location.origin + '/appointment/' + entry.dataset.visitId;
            // Release closes the panel but leaves the previous row's URLs on its hidden pane.
            const owner = active ? row : all('main .visit-entry').find(entry =>
                details?.href === visitUrl(entry) + '?return_to=dashboard');
            const bound = owner && /^[1-9]\d*$/.test(owner.dataset.visitId)
                && details?.href === visitUrl(owner) + '?return_to=dashboard'
                && !details.hidden && (!!edit === !!owner.dataset.editHref)
                && (!edit || (!edit.hidden && edit.href === visitUrl(owner) + '/edit?return_to=dashboard'));
            const cleared = links.every(link => link.hidden && !link.hasAttribute('href'));
            check(actions && details && details !== edit && selected.length === Number(active)
                && !actions.querySelector('details,[required],[form],[formaction],[onclick],[aria-invalid=true],[popovertarget]')
                && all(interactive, actions).every(node => node.matches('a[data-file-link],a[data-encounter-link]') || links.includes(node))
                && links.every(link => link.textContent.trim() && !link.matches('[target],[download],[role],[tabindex],[contenteditable]'))
                && (reviewed ? bound && links.every(direct) : active ? cleared : bound || cleared)
                && dismiss?.getAttribute('aria-label')?.trim() && all('[data-dismiss-visit]', pane).length === 1
                && (active ? exposed(pane) && (sheet ? direct(dismiss) : !visible(dismiss))
                    && tools?.querySelector(':scope > .visit-action')
                    && routine.every(control => direct(control) || (reviewed && control.hidden
                        && control.matches('.visit-action-group > a:not(.encounter-btn):not([data-assign-chair])')
                        && control.href === details.href))
                    && all('.visit-focus-links > a[href]',pane).every(direct)
                    && (reviewed || direct(tools.querySelector('a[href]')))
                    : !tools?.children.length && pane.parentElement.matches('[data-visit-dock]')),
                'dashboard visit actions and secondary links');
        }
    }
    const calendar = ['/appointment/calendar', '/appointments/calendar'].includes(location.pathname);
    if (calendar) {
        const filters = document.querySelector('main > .calendar-workspace > form.calendar-search > div#calendar-filter-panel[role=group]');
        check(exposed(filters) && directControls(filters, [
            '.calendar-filters input#calendarSearchFilter[type=search][name=search]',
            '.calendar-filters select#calendarStatusFilter[name=status]',
            '.calendar-filters select#calendarTypeFilter[name=type]',
            '.calendar-filters > .calendar-apply > button[type=submit]:not([name])',
            '.calendar-filters > .calendar-apply > a#calendarClearFilters[href]'
        ]), 'direct calendar filters');
        allowPanel('main > details#calendar-context-panel.calendar-context-disclosure');
        const grid = !!document.querySelector('main .calendar-workspace.calendar-enhanced');
        const day = 'main .calendar-search > .calendar-switch-day ';
        check(direct(document.querySelector(day + '#calendar-date[type=date]'))
            && direct(document.querySelector(day + 'button[type=submit]')), 'direct calendar date');
        check(['prev','next'].every(key => direct(document.querySelector(grid
            ? '#calendar .fc-' + key + '-button' : day + 'a[data-calendar-' + key + ']'))), 'direct calendar navigation');
        const schedule = document.querySelector(grid ? '#calendar-grid #calendar' : '#calendar-daily [data-doctor-dayboard]');
        check(shown(schedule) && !schedule.closest('details'), 'direct calendar schedule');
        if (document.querySelector('main #booking-create-dialog')) {
            check(direct(document.querySelector('main .calendar-heading a[data-calendar-book][href]')), 'direct booking');
        }
        for (const link of all('main [data-calendar-book],main [data-calendar-list],main [data-calendar-mode]')) {
            check(link.matches('.calendar-heading a[href]') && direct(link), 'direct calendar actions');
        }
    }
    const tab = params.get('tab');
    const whatsapp = ['/settings', '/settings/whatsapp'].includes(location.pathname)
        && (tab === 'whatsapp' || (tab === 'communications' && params.get('subtab') === 'whatsapp')
            || (location.pathname === '/settings/whatsapp' && tab === null));
    if (whatsapp) {
        const reference = 'main .settings-content > .settings-messaging > .settings-message-reference > ';
        allowPanel(reference + 'section[aria-labelledby=wa-staff] > details.settings-example');
        allowPanel(reference + 'details[data-wa-history][data-wa-current]', [':scope > button[type=button][data-settings-test]']);
        // Unavailable workflows can only be switched off. Available switches and their save stay direct.
        const preferences = 'main .settings-content > section[aria-labelledby=wa-preferences]';
        allowPanel(preferences + ' > details[data-wa-preferences]');
        const form = document.querySelector(preferences + ' > form[data-wa-form]');
        const switches = all('main .settings-content input[role=switch]');
        // The review notice is emitted for editors only, even before a check is requested.
        const editor = document.querySelector('main .settings-message-status [data-wa-review]');
        if (document.querySelector('main .settings-message-status > #wa-status[data-wa-current]')) {
            check(switches.length && (!editor || form), 'available WhatsApp preferences');
        } else if (editor) {
            check(direct(document.querySelector('main .settings-message-status a[data-wa-support]'))
                || (direct(document.querySelector('main .settings-message-status #wa-request'))
                    && direct(document.querySelector('main .settings-message-status button[data-wa-copy]'))),
                'direct WhatsApp setup');
        }
        if (form) {
            const save = ':scope > .settings-save > button[type=submit]';
            if (switches.length) check(direct(form.querySelector(save)), 'direct WhatsApp save');
            allowPanel(preferences + ' > form[data-wa-form] > details[data-wa-preferences]',
                switches.length ? [] : [save + '[data-wa-disable-save]'],
                ':scope > .settings-alert-preferences > label.settings-switch > input[type=checkbox][name^="trigger_toggles["][value="0"]:not([role])');
        }
        for (const key of ['#wa-status','[data-wa-attempt]','[data-wa-test]','#wa-staff']) {
            const item = document.querySelector('main .settings-messaging ' + key);
            check(shown(item) && !item.closest('details'), 'direct WhatsApp status');
        }
        for (const action of all('main [data-wa-support],main [data-wa-copy],main #wa-request,main [data-wa-pause]')) {
            check(direct(action), 'direct WhatsApp actions');
        }
        for (const field of switches) {
            check(!field.closest('details') && (field.disabled ? shown(field) : direct(field)), 'direct WhatsApp switches');
        }
    }
    if (location.pathname === '/reports') {
        const types = new Map([
            ['overview', []], ['patients', []], ['examinations', ['examination_type']],
            ['appointments', ['appointment_status', 'appointment_type']],
            ['treatments', ['treatment_status', 'treatment_type']]
        ]);
        const type = params.get('report_type') ?? 'overview';
        const reports = 'main > .reports-workspace';
        const workspace = document.querySelector(reports);
        const filters = reports + ' > form#report-filters.report-filters[method=get]';
        const form = document.querySelector(filters);
        const links = all(reports + ' > .reports-navigation > a[href]');
        check(types.has(type) && form?.querySelector('input[type=hidden][name=report_type]')?.value === type
            && exposed(workspace?.querySelector('.reports-navigation > [aria-current=page]'))
            && links.every(direct) && [...types.keys()].every(key => key === type || links.some(link => {
                const url = new URL(link.href);
                return url.origin === location.origin && url.pathname === '/reports' && url.searchParams.get('report_type') === key;
            })), 'direct report navigation');
        check(directControls(form, ['.form-field > select#dateRange[name=date_range]',
            ':scope > .reports-filter-actions > button.primary[type=submit]']), 'direct report period and apply');
        const period = all(reports + ' > .record-heading .report-period > span');
        check(period.length === 2 && period.every(exposed) && exposed(workspace?.querySelector('.reports-summary'))
            && direct(workspace?.querySelector('button[data-report-print]')), 'direct report scope, totals and print');
        if (workspace?.querySelector('#report-exports,[popovertarget=report-exports]')) {
            check(direct(workspace.querySelector('button[popovertarget=report-exports]'))
                && workspace.querySelector('#report-exports[popover]'), 'direct report export menu');
        }
        const tables = all(reports + ' button[data-report-table]');
        const active = all(reports + ' .report-detail-panel:not([hidden])');
        const table = active[0]?.querySelector('.grid-scroll > table.report-detail-table');
        // Wide tables may scroll inside their visible, keyboard-accessible viewport.
        check(tables.length && tables.every(direct) && active.length === 1
            && directControls(active[0], ['input[data-report-search]', 'select[data-report-size]'])
            && direct(table?.parentElement) && visible(table) && !table.matches('[aria-hidden=true],[inert]'),
            'direct report records');

        const options = filters + ' > details.report-options';
        const field = ':scope > .report-filter-grid > .form-field > ';
        const controls = [':scope > p#report-period-error[role=alert][hidden]'];
        const custom = form?.querySelector('[name=date_mode]')?.value === 'custom';
        const requiredDates = [];
        for (const name of ['custom_from', 'custom_to']) {
            const date = 'input[type=date]#report-' + name + '[name=' + name + ']';
            const input = form?.querySelector(date);
            const enhanced = input?.parentElement.matches('.studio-date-field');
            const selector = field + (enhanced ? '.studio-date-field > ' : '') + date;
            controls.push(selector);
            if (enhanced) controls.push(selector + ' + button.studio-date-trigger[type=button][aria-label]:not([name])');
            if (custom) requiredDates.push(input);
        }
        check(requiredDates.every(date => date?.required && usable(date)), 'visible custom report dates');
        if (type === 'overview') {
            controls.push(field + 'select#compareMode[name=compare_mode]');
        } else if (types.has(type)) {
            for (const name of types.get(type)) controls.push(field + 'select#report-' + name + '[name=' + name + ']');
            const patient = ':scope > .report-filter-grid > .report-patient-filter > ';
            const select = 'select#patientFilter[name=patient_id]';
            // Both local and remote Studio pickers retain the submitted select and add a combobox.
            if (form?.querySelector('#patientFilter:is([data-studio-patient-picker],[data-studio-local-picker])')) {
                const picker = patient + '.studio-combobox > ';
                const popup = picker + '.studio-combobox-panel > ';
                const page = popup + '.patient-picker-pages > button[type=button]:not([name])';
                controls.push(picker + select + '[data-picker-bound=true][aria-hidden=true][tabindex="-1"]',
                    picker + 'input#patientFilter-search[type=text][role=combobox][aria-controls=patientFilter-options]:not([name])',
                    picker + 'button.patient-picker-clear[type=button][aria-label]:not([name])',
                    popup + '#patientFilter-options[role=listbox]', popup + 'button.secondary[type=button]:not([name])',
                    page + ':first-child', page + ':nth-child(2):last-child');
            } else {
                controls.push(patient + select);
            }
        }
        const panel = document.querySelector(options);
        if (panel) {
            const applied = all('select', panel).some(select => select.value !== (select.id === 'compareMode' ? 'none' : ''));
            check(!applied || panel.open, 'visible applied report filters');
            if (panel.open) {
                check(all('select:not(#patientFilter[data-picker-bound=true]),input,button.studio-date-trigger', panel).every(usable),
                    'usable expanded report filters');
            }
        }
        if (types.has(type)) exactPanel(options, controls, 'only supplementary report filters', requiredDates);
    }
    const visit = location.pathname.match(/^\/appointments?\/(\d+)$/);
    if (visit) {
        const root = 'main > .visit-workspace';
        const actions = root + ' > .record-layout--visit > .record-next > .record-next-actions';
        const other = actions + ' > details';
        const workspace = document.querySelector(root);
        const facts = all(root + ' > .visit-facts .record-visit-context dd');
        check(exposed(workspace?.querySelector('.record-heading h1')) && facts.length >= 3 && facts.every(exposed),
            'direct visit identity, time, doctor and room');
        check(directControls(workspace, ['.record-heading nav > a[href]', '[data-clinical-print] button[type=submit]'])
            && all(root + ' :is(.record-heading,.record-trace,.appointment-contact-form) :is(a,button,textarea)').every(direct),
            'direct visit record and care actions');

        // TodayRoutingService picks the routine next step. Never infer that a
        // transition is secondary from its button styling or position alone.
        const next = new Map([['scheduled','arrived'], ['confirmed','arrived'], ['arrived','in_chair'],
            ['ready','in_chair'], ['in_chair','checkout'], ['checkout','completed']]);
        const path = '/appointment/' + visit[1];
        const primary = document.querySelector(actions + ' > form:has(> button.primary[type=submit])');
        const current = completion?.stage;
        const editable = completion?.can_edit;
        const edits = all(root + ' a[href]').filter(link => link.pathname === path + '/edit');
        check(typeof editable === 'boolean' && edits.length === Number(editable) && edits.every(direct),
            'independent visit edit permission');
        const state = editable ? completion?.chair_state : null;
        const waiting = ['available','busy','closed','short','failed','setup'].includes(state);
        const blocked = waiting && state !== 'available';
        const assigning = state === 'available' || state === 'busy';
        const disabled = new Set();
        const target = form => form?.querySelector('input[type=hidden][name=status]')?.value;
        const revision = form => form?.querySelector('input[type=hidden][name=record_revision]')?.value;
        const csrfName = document.querySelector('meta[name=csrf-name]')?.content;
        const dashboard = params.getAll('return_to').length === 1 && params.get('return_to') === 'dashboard';
        const destination = path.slice(1) + (dashboard ? '?return_to=dashboard' : '');
        const transition = form => form.method === 'post' && form.action === location.origin + path + '/transition'
            && csrfName && form.querySelector('input[type=hidden][name="' + CSS.escape(csrfName) + '"]')?.value
            && form.querySelector('input[type=hidden][name=expected_status]')?.value === current
            && form.querySelector('input[type=hidden][name=return_to]')?.value === destination
            && /^[a-f0-9]{64}$/.test(revision(form)) && revision(form) === revision(primary);
        const forms = all(actions + ' > form');
        const chair = primary?.querySelector(':scope > fieldset#assign-chair');
        const resources = ['assign_walk_in','provider_user_id','room_id'];
        check((waiting || state == null) && all(root + ' #assign-chair').length === Number(waiting)
            && resources.every(name => all(actions + ' [name="' + name + '"]').length === Number(assigning)),
            'chair fields only for assignable walk-ins');
        if (waiting) {
            check(['arrived','ready'].includes(current) && target(primary) === 'in_chair'
                && exposed(chair) && chair.getAttribute('tabindex') === '-1', 'walk-in chair assignment');
        }
        if (chair && waiting) {
            const recovery = all(':scope > .booking-setup-actions > a[href]',chair);
            const refresh = recovery[0];
            const nonce = new URLSearchParams(refresh?.search).get('availability');
            check(direct(refresh) && /^[a-f0-9]{16}$/.test(nonce) && !params.getAll('availability').includes(nonce)
                && refresh.href === location.origin + path + '?availability=' + nonce
                    + (dashboard ? '&return_to=dashboard' : '') + '#assign-chair'
                && recovery.length === (blocked ? 2 : 1)
                && (!blocked || (direct(recovery[1]) && recovery[1].href === location.origin + '/dashboard')),
                'fresh visit availability and queue return');
            const status = chair.querySelector(':scope > p[role=status]');
            const reasons = locale === 'ar' ? {
                busy: 'لا يتوفر طبيب وغرفة معًا الآن.', closed: 'العيادة مغلقة الآن.',
                short: 'الوقت المتبقي قبل الإغلاق لا يكفي لهذه الزيارة.',
                failed: 'تعذّر التحقق من توفر الأطباء والغرف. حدّث التوفر.',
                setup: ['لم تتم إضافة طبيب أو غرفة علاج بعد.', 'لم تتم إضافة طبيب بعد.', 'لم تتم إضافة غرفة علاج بعد.']
            } : {
                busy: 'No doctor and room are available together right now.', closed: 'The clinic is closed now.',
                short: 'There is not enough time for this visit before closing.',
                failed: 'Could not check doctors and rooms. Refresh availability.',
                setup: ['No doctor and no treatment room are set up.', 'No doctor is set up.', 'No treatment room is set up.']
            };
            const stillWaiting = locale === 'ar' ? 'المريض ما زال في الانتظار.' : 'The patient is still waiting.';
            check(blocked ? exposed(status) && [reasons[state]].flat().some(reason =>
                status.innerText.trim() === reason + ' ' + stillWaiting) : !status, 'chair availability explanation');
            if (state === 'setup') {
                const manager = locale === 'ar' ? 'اطلب من مسؤول العيادة يكمّل الإعدادات.' : 'Ask the clinic manager to finish setup.';
                const setup = all(':scope > a',chair);
                check(setup.every(link => direct(link) && [location.origin + '/users/create?from=hours',
                    location.origin + '/settings?tab=hours#setting-room-name-new'].includes(link.href))
                    && (setup.length || all(':scope > p',chair).some(p => exposed(p) && p.innerText.trim() === manager)),
                    'chair setup recovery');
            }
            if (assigning) {
                check(chair.querySelector('input[type=hidden][name=assign_walk_in][value="1"]:enabled'), 'assignment marker');
                for (const name of resources.slice(1)) {
                    const field = chair.querySelector('select[name="' + name + '"]');
                    const choices = field ? all('option:not([value=""])', field) : [];
                    const busy = choices.length > 0 && choices.every(option => option.disabled);
                    if (busy) disabled.add(field);
                    check(field?.required && choices.length && exposed(field)
                        && (busy ? field.disabled && !field.value : direct(field)), 'required chair resources');
                }
                check((disabled.size > 0) === blocked, 'chair resources agree with availability');
            }
        }
        if (editable && (current === 'in_chair' || current === 'checkout')) {
            const warning = document.querySelector(actions + ' > .booking-warning');
            const examRequired = locale === 'ar' ? 'احفظ فحصًا لهذه الزيارة قبل إنهائها.' : 'Save an examination for this visit before finishing it.';
            const skip = completion?.can_skip_reception === true;
            if (current === 'in_chair' && skip) next.set(current,'completed');
            const finish = forms.find(form => target(form) === 'completed');
            const overrides = all('[name=checkout_override],[name=checkout_override_reason]',workspace);
            check(typeof completion?.can_skip_reception === 'boolean'
                && typeof completion.requires_examination === 'boolean' && typeof completion.requires_override === 'boolean'
                && (!skip || (!completion.requires_examination && !completion.requires_override))
                && (completion.requires_examination ? !finish && exposed(warning) && warning.innerText.trim() === examRequired : !!finish)
                && (completion.requires_override ? overrides.length === 2
                    && direct(finish?.querySelector('input[type=checkbox][name=checkout_override][value="1"][required]'))
                    && direct(finish?.querySelector('textarea[name=checkout_override_reason][required][minlength="10"][maxlength="500"]'))
                    : !overrides.length), 'visit completion assessment');
        }
        const examBlocked = current === 'checkout' && completion?.requires_examination;
        check(next.has(current) || ['completed','cancelled','no_show'].includes(current), 'independent visit stage');
        if (editable === false) {
            check(!forms.length && !all('main form').some(form => new URL(form.action).pathname === path + '/transition')
                && !document.querySelector(actions + ' [name=status]'), 'no denied visit transitions');
        } else if (examBlocked) {
            check(!forms.length && !document.querySelector(other + ' form'), 'exam required before checkout completion');
        } else if (next.has(current) || forms.length) {
            const stages = [next.get(current)];
            if (current === 'in_chair' && !completion?.can_skip_reception && !completion?.requires_examination) stages.push('completed');
            check(primary && next.has(current) && target(primary) === stages[0]
                && forms.length === stages.length && stages.every(stage => forms.some(form => target(form) === stage))
                && forms.every(form => {
                    const button = form.querySelector(':scope > button[type=submit]');
                    return form.querySelectorAll('button[type=submit],input[type=submit]').length === 1
                        && transition(form) && (blocked && form === primary ? exposed(button) && button.disabled : direct(button));
                }), 'direct next visit stage');
        }
        check(all(root + ' .record-next-actions :is([required],[name=checkout_override],[name=checkout_override_reason])')
            .every(field => disabled.has(field) || direct(field)), 'direct visit completion review');
        if (document.querySelector(other)) {
            const controls = [':scope > summary.button.secondary'];
            const seen = new Set();
            for (const [index, form] of all(other + ' > form').entries()) {
                const stage = target(form);
                const exceptional = (stage === 'cancelled' && ['scheduled','confirmed','arrived','ready'].includes(current))
                    || (stage === 'no_show' && ['scheduled','confirmed'].includes(current))
                    || (stage === 'confirmed' && current === 'scheduled');
                if (!exceptional || seen.has(stage) || !transition(form) || !csrfName
                    || form.querySelector('input[name=expected_status]')?.value !== current) continue;
                seen.add(stage);
                const row = ':scope > form:nth-of-type(' + (index + 1) + ')';
                controls.push(row, row + ' > button[type=submit]:not([name]).' + (stage === 'confirmed' ? 'secondary' : 'destructive'));
                for (const name of [csrfName, 'status', 'expected_status', 'record_revision', 'return_to']) {
                    controls.push(row + ' > input[type=hidden][name="' + CSS.escape(name) + '"]');
                }
            }
            if (workspace.querySelector('dialog#visit-delete-dialog')) {
                controls.push(':scope > button.destructive[type=button][data-dialog=visit-delete-dialog]:not([name])');
            }
            exactPanel(other + ':has(> form, > button)', controls, 'only exceptional visit actions');
        }
    }
    if (/^\/contracts\/(?:create\/\d+|\d+\/edit)$/.test(location.pathname)) {
        const builder = 'main > form#contractForm.contract-build';
        const form = document.querySelector(builder);
        const chart = builder + ' > section.form-section > .contract-chart-layout';
        exactPanel(chart + ' > div > details.contract-legend:has(> .contract-condition-legend)', [], 'reference-only chart legend');
        const terms = ['terms_conditions','payment_terms','duration_plan','notes'].map(name =>
            ':scope > .contract-build-terms > .form-field > textarea#contract-' + name + '[name=' + name + ']');
        exactPanel(builder + ' > details.form-section', terms, 'only optional contract terms');
        check(exposed(document.querySelector('main > .contract-build-context'))
            && exposed(form?.querySelector('#odontogramSvgWrapper')) && exposed(form?.querySelector('.contract-findings'))
            && directControls(form, ['select#contract-tooth-choice', 'button#contract-tooth-open', 'button#batchModeToggleBtn'])
            && all(builder + ' [data-edit-tooth]').every(direct), 'direct contract patient and chart');
        check(direct(form?.querySelector('button#addItemBtn')) && exposed(form?.querySelector('#itemsBody'))
            && all(builder + ' #itemsBody :is(input:not([type=hidden]),textarea,button)').every(direct), 'direct contract items');
        check(directControls(form, ['select#contract-currency[name=currency]', 'input#contractTotalInput[name=total_cost]',
            'textarea#contract-cost_details[name=cost_details]', 'footer > button#save-contract[type=submit]',
            'footer > a[data-form-cancel][href]']), 'direct contract cost, save and cancel');
    }
    if (location.pathname === '/rbac/setup') {
        const refresh = document.querySelector('#maintenance-status-refresh');
        check(direct(refresh) && refresh.form?.method === 'get'
            && refresh.form.action === location.origin + '/rbac/setup#maintenance-status', 'direct maintenance comparison');
        const commands = ['sync', 'init'].map(key =>
            'button[type=button][aria-haspopup=dialog][data-maintenance-action=' + key
            + '][data-url="' + location.origin + '/rbac/' + key + '"]');
        check(allowPanel('.maintenance-page > details.maintenance-actions',
            ['a[href="' + location.origin + '/rbac/status"]', ...commands], null, {exact:true})
            && document.querySelector('#maintenance-confirm form[method=post] #maintenance-acknowledgment[required][pattern=CONFIRM]'),
            'separate access maintenance confirmation');
    }
    if (location.pathname.startsWith('/controlplane/')) {
        const main = document.querySelector('.platform-shell #studio-workspace > main#main');
        const path = location.pathname;
        const base = location.origin + '/controlplane/';
        const find = selector => main?.querySelector(selector);
        const csrf = document.querySelector('meta[name=csrf-name]')?.content;
        const hidden = name => 'input[type=hidden][name="' + CSS.escape(name) + '"]';
        const post = (route, names, fields, submit = 'footer > button.primary[type=submit]') => {
            const form = ':scope > form[method=post][action="' + base + route + '"]';
            return [form, ...[csrf, ...names].map(hidden).concat(fields, submit).map(field => form + ' > ' + field)];
        };
        check(main && csrf, 'platform workspace');

        // A platform panel can own an independent operation (e.g. extending a term).
        // Account for every control, including CSRF, JS enhancements and required fields.
        // A hidden summary is valid only inside a closed create dialog, a closed
        // template editor's passive reference, or the inactive manual JSON option.
        function platformPanel(panel, selectors = [], dormant = false) {
            const summary = panel?.firstElementChild;
            const task = panel?.matches('.clinic-main :is(div.clinic-advanced,div.clinic-sender)');
            if (task ? !summary?.matches('h3') : !summary?.matches('summary') || !panel.matches('details')) return false;
            const title = summary.querySelector(':scope > h3 > span:first-child') || summary;
            const named = Array.from(title.childNodes).some(node =>
                node.nodeType === Node.TEXT_NODE && /\p{L}/u.test(node.textContent));
            check(named && !summary.matches('[role],[aria-label],[aria-labelledby],[hidden],[aria-hidden=true],[inert]')
                && (task ? exposed(summary) : summary.tabIndex >= 0 && (dormant ? !visible(summary)
                    : usable(summary) && shown(title) && parseFloat(getComputedStyle(title).fontSize) > 0)),
                'named keyboard platform summary');
            if (panel.querySelector('[aria-required=true],[aria-invalid=true],[formaction],[form],[onclick],[popovertarget]')) return false;
            const allowed = new Set([summary]);
            for (const selector of selectors) {
                const nodes = all(selector, panel);
                if (nodes.length !== 1 || allowed.has(nodes[0])) return false;
                const node = nodes[0];
                if (node.matches('form[method=post]') && !node.querySelector(hidden(csrf) + ':enabled')?.value) return false;
                if (node.hasAttribute('required') && !selector.includes('[required]')) return false;
                if (node.matches('details') && !secondary.has(node)) return false;
                if ((task || panel.open) && !dormant && node.matches('input:not([type=hidden]),select,textarea,button,a')
                    && !usable(node)) return false;
                allowed.add(node);
            }
            for (const node of all(interactive + ',summary,[required]', panel)) {
                const owner = node.parentElement.closest(task ? 'details,.clinic-advanced,.clinic-sender' : 'details');
                if (owner === panel ? !allowed.has(node) : !secondary.has(owner)) return false;
            }
            secondary.add(panel);
            return true;
        }

        const onboard = 'a.button.primary[href="' + base + 'onboarding/clinic/create"]';
        if (path === '/controlplane/dashboard') {
            check(directControls(find('.platform-overview-actions'), [onboard, 'a[href="' + base + 'operations"]'])
                && ['clinics','users','plans'].every(route => direct(find('.platform-overview-band > a[href="' + base + route + '"]')))
                && ['plan-requests?request_status=pending','clinics','operations'].every(route =>
                    direct(find('.platform-overview-queue > a[href="' + base + route + '"]'))), 'direct platform destinations');
            const plan = find('.platform-trend-grid > section[data-trend=plan_distribution]');
            const panel = plan?.querySelector(':scope > details.platform-plan-breakdown');
            const heading = 'platform-trend-plan_distribution';
            const table = plan?.querySelector('table[aria-labelledby=' + heading + ']');
            const rows = table?.tBodies[0]?.rows.length;
            check(exposed(plan) && table && (rows > 14 ? panel?.contains(table)
                && shown(panel.querySelector('summary > h3#' + heading + ' bdi'))
                && platformPanel(panel, [':scope > .grid-scroll[role=region][tabindex="0"][aria-labelledby=' + heading + ']'])
                : exposed(plan.querySelector('h3#' + heading)) && exposed(table.closest('.grid-scroll')) && visible(table)),
                'only long plan breakdown folded');
        }

        if (['/controlplane/clinics','/controlplane/users'].includes(path)) {
            const clinics = path.endsWith('/clinics');
            const directory = find('#platform-directory[data-mode=' + path.split('/').pop() + ']');
            const filters = directory?.querySelector('form#platform-directory-filters');
            check(directControls(filters, ['input[type=search][name=q]', 'select[name=status]', 'button[type=submit]',
                'button[data-directory-reset]']) && (!clinics || (direct(find('.page-title-row > ' + onboard))
                && direct(filters.querySelector('select[name=plan_id]')))), 'direct platform directory filters and creation');
            const tools = directory?.querySelector('.platform-directory-heading > details.platform-directory-tools');
            check(platformPanel(tools, ['select#platform-directory-order:not([name])', 'select#platform-directory-length:not([name])',
                ...['csv','print','refresh'].map(key => 'button[type=button][data-directory-' + key + ']:not([name])')])
                && (params.has('size') || tools.querySelector('#platform-directory-length').value === '100'),
                'only directory sort, size, output and refresh');
            const table = directory?.querySelector('#platform-directory-table:not([aria-busy=true])');
            let labels;
            try { labels = JSON.parse(find('#platform-directory-config')?.textContent || '{}').labels; }
            catch { check(false, 'platform directory configuration'); }
            const feedback = directory?.querySelector('[data-directory-feedback]');
            const records = table?.tBodies[0]?.rows;
            const pager = directory?.querySelector('.platform-directory-pagination');
            const singlePage = pager?.matches(':has([data-directory-prev]:disabled):has([data-directory-next]:disabled)');
            check(records && labels && exposed(feedback)
                && (records.length ? feedback.textContent.startsWith(labels.showing) : feedback.textContent === labels.empty)
                && ['prev','next'].every(key => {
                    const button = directory.querySelector('button[data-directory-' + key + ']');
                    return singlePage ? button?.disabled && !shown(pager) : button?.disabled ? exposed(button) : direct(button);
                }), 'settled platform directory and direct paging');
            for (const row of records ?? []) {
                const link = row.querySelector('a.platform-directory-identity[href]');
                const actions = all('td:last-child button.button[type=button][aria-label]', row);
                check(direct(link) && link.origin === location.origin && link.pathname.startsWith(path + '/')
                    && /^[1-9]\d*$/.test(link.pathname.slice(path.length + 1))
                    && labels?.review && actions[0]?.textContent.trim() === labels.review && actions.every(direct),
                    'direct platform record and review');
            }
        }

        const clinic = path.match(/^\/controlplane\/clinics\/([1-9]\d*)$/);
        if (clinic) {
            const heading = find('.clinic-heading');
            const tasks = ['overview','access','subscription','billing','whatsapp','lifecycle'];
            const sections = tasks.map(task => find('#clinic-' + task));
            const current = find('.clinic-sections [aria-current=location]');
            check(exposed(heading?.querySelector('h1')) && direct(heading?.querySelector('.clinic-back'))
                && sections.every(section => section && direct(find('.clinic-sections a[href="#' + section.id + '"]'))
                    && section.hidden === (current?.hash !== '#' + section.id))
                && sections.filter(shown).length === 1 && all('.clinic-sections a').length === tasks.length,
                'direct platform clinic and sections');
            check(heading.querySelector('p bdi[dir=ltr]')?.textContent === '#' + clinic[1]
                && !heading.querySelector('details'), 'informational clinic identity');
            // Inspect every task at the current width without activating links, changing focus
            // or sending a request. Restore the exact section state before returning.
            const inactive = sections.filter(section => section?.hidden);
            const selected = all('.clinic-tasks button[aria-pressed=true]');
            function selectTask(panel) {
                if (!panel || !panel.parentElement.querySelector('.clinic-tasks')) return;
                const button = find('.clinic-tasks button[aria-controls="' + panel.id + '"]');
                check(direct(button) && button.textContent.trim() === panel.querySelector('h3').textContent.trim(),
                    'direct and named clinic action');
                button.click();
                check(button.getAttribute('aria-pressed') === 'true' && exposed(panel)
                    && all(':scope > [data-clinic-task]:not([hidden])',panel.parentElement).length === 1,
                    'one clinic action, all others inactive');
            }
            try {
            for (const section of inactive) section.hidden = false;
            check(direct(find('#clinic-support form[data-clinic-review] button[type=submit],#clinic-support a[href^="#clinic-"]'))
                && exposed(find('#clinic-overview .clinic-plan')) && exposed(find('#clinic-overview .clinic-summary')),
                'direct clinic entry after subscription and administrator');
            check(sections.every(section => exposed(section?.querySelector('h2')))
                && !find('.clinic-main details'), 'visible clinic tasks');
            check(exposed(find('#clinic-access .clinic-state')) && direct(find('#clinic-billing header a[href]'))
                && all('#clinic-access :is(a,button),[data-clinic-invoice] a').every(direct), 'direct administrator and billing');
            const access = find('#clinic-access > .clinic-advanced:has(> dl.clinic-authority-facts)');
            if (access) check(platformPanel(access), 'administrator access facts');
            const billing = find('#clinic-billing > .clinic-advanced');
            if (billing) check(platformPanel(billing) && exposed(billing.querySelector(':scope > dl.platform-invoice-metrics')),
                'informational billing totals');
            const sub = 'clinics/' + clinic[1] + '/subscription/';
            const term = key => find('#clinic-subscription > div.clinic-advanced:has(> form[action="' + base + sub + key + '"])');
            const expected = ['expected_subscription_id','expected_updated_at'];
            const {subscription_state:state, stored_status:stored, retry_operation:retry, bounded,
                start_at:from, end_at:until, grace_days:days, grace_until:deadline} = completion ?? {};
            const renew = stored === 'active' && (state === 'expired' || state === 'grace');
            const arabic = locale === 'ar';
            const labels = arabic
                ? {active:'نشط',grace:'فترة السماح',expired:'منتهي الصلاحية',paused:'موقوف مؤقتًا',missing:'بلا اشتراك',canceled:'ملغى'}
                : {active:'Active',grace:'Grace period',expired:'Expired',paused:'Paused',missing:'No subscription',canceled:'Canceled'};
            const status = find('#clinic-subscription header .clinic-state');
            const facts = all('#clinic-subscription > .clinic-subscription-facts dd');
            const timestamp = value => /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(value);
            check(exposed(status) && status.innerText.trim() === labels[state] && (state === 'missing' ? !facts.length
                : facts.length === 3 && facts.every(exposed) && facts[0].innerText.trim()
                    && (from === null || timestamp(from)) && facts[1].innerText.trim() === (from ? from + ' UTC' : '—')
                    && (bounded ? timestamp(until) : until === null)
                    && facts[2].innerText.trim() === (bounded ? until + ' UTC' : arabic ? 'بلا تاريخ انتهاء' : 'No end date')),
                'direct subscription status and dates');
            const notice = find('#clinic-subscription > dl + p.form-notice');
            check(state === 'grace' ? exposed(notice) && /^\d{4}-\d\d-\d\d \d\d:\d\d$/.test(deadline)
                && notice.innerText.trim() === (arabic ? 'تنتهي فترة السماح في \u2066' + deadline + '\u2069 بالتوقيت العالمي.'
                    : 'Grace period ends on ' + deadline + ' UTC.') : !notice, 'independent grace deadline');
            const editable = ['active','grace','paused'].includes(state);
            const extend = term('extend');
            const grace = term('grace');
            const dates = term('update-dates');
            check(Object.hasOwn(labels, state) && (state === 'missing' ? stored === null : state === stored || renew)
                && typeof bounded === 'boolean' && completion?.renew_today === renew && !!extend === (stored === 'active')
                && !!dates === editable, 'independent subscription standing');
            if (retry) check(exposed(({extend, grace, start:term('start'), dates, cancel:dates})[retry])
                && !inactive.includes(find('#clinic-subscription')), 'visible subscription retry');
            if (extend) {
                selectTask(extend);
                const marker = 'input[type=hidden][name=renew_today][value="1"]:enabled';
                check(platformPanel(extend, post(sub + 'extend', [...expected,'expected_end_at'],
                    ['.form-field > select#clinic-duration[name=duration][required]', ...(renew ? [marker] : [])]))
                    && exposed(extend), 'only subscription extension');
            }
            check(!!grace === (stored === 'active' && bounded) && (!renew || bounded)
                && (!extend || extend.querySelector(hidden('expected_end_at'))?.value === (until ?? '__NULL__')),
                'bounded grace availability');
            selectTask(grace);
            if (grace) check(platformPanel(grace, post(sub + 'grace', [...expected,'expected_end_at','expected_grace_days'],
                ['.form-field > input#clinic-grace[type=number][name=grace_days][min="0"][max="65535"][required]']))
                && Number.isInteger(days) && days >= 0 && days <= 65535
                && grace.querySelector('#clinic-grace').value === String(days)
                && grace.querySelector(hidden('expected_grace_days')).value === String(days)
                && grace.querySelector(hidden('expected_end_at')).value === until
                && exposed(grace), 'only bounded grace adjustment');
            const start = term('start');
            const plans = 'a.button.secondary[href="' + base + 'plans"]';
            const change = start || find('#clinic-subscription > div.clinic-advanced:has(> ' + plans + ')');
            selectTask(change);
            check(platformPanel(change, start ? post(sub + 'start', ['expected_subscription_review'], [
                '.form-field > select#clinic-plan[name=plan_id][required]',
                '.form-field > select#clinic-start-duration[name=duration][required]',
                'label.clinic-pause > input[type=checkbox][required]:not([name])'
            ]) : [':scope > ' + plans]) && exposed(change),
                'new term or plan and visible initial setup');
            selectTask(dates);
            if (dates) check(exposed(dates) && platformPanel(dates, [
                ...post(sub + 'update-dates', [...expected,'expected_start_at','expected_end_at','time_basis'],
                    ['start_at','end_at'].map(key => '.form-field > input[type=datetime-local][name=' + key + ']')),
                ...post(sub + 'cancel', [...expected,'canceled_reason'], [])
            ]), 'only subscription date correction and cancellation');

            const wa = find('#clinic-whatsapp');
            const pause = 'whatsapp/emergency-pause';
            const reason = wa?.querySelector(':scope > div.clinic-sender:has(#clinic-pause-reason)');
            if (reason) {
                selectTask(reason);
                const origin = params.get('from');
                const context = origin === 'policies' ? ['from','q','page'] : origin ? ['from'] : [];
                check(reason.querySelector('input[name=suspend][value="1"]') && platformPanel(reason,
                    post(pause, ['clinic_id','policy_revision','suspend',...context],
                        ['.form-field > input#clinic-pause-reason[name=suspended_reason]'])), 'only paused clinic reason update');
            }
            const unreadable = wa?.querySelector(':scope > .form-notice--error');
            const policy = wa?.querySelector(':scope > form[action="' + base + 'whatsapp/policy"]');
            selectTask(policy);
            check(exposed(wa?.querySelector('.clinic-policy-state')) && direct(wa.querySelector('header a[href]'))
                && (policy ? directControls(policy, ['footer button[type=submit]', '.clinic-policy-limits input[required]'])
                    && all('input[required],input[role=switch]:enabled', policy).every(direct) : exposed(unreadable)),
                'direct clinic policy');
            const emergency = wa.querySelector(':scope > form[action="' + base + pause + '"]');
            selectTask(emergency);
            check((reason && !policy) || direct(emergency?.querySelector('button[type=submit]')), 'direct emergency pause');
            const sender = wa?.querySelector(':scope > div.clinic-sender:has(> .clinic-contact-facts)');
            selectTask(sender);
            check(platformPanel(sender), 'reference-only sender details');
            } finally {
                for (const button of selected) button.click();
                for (const section of inactive) section.hidden = true;
            }
        }

        const listing = path === '/controlplane/invoices';
        if (listing || path === '/controlplane/invoices/create') {
            const dialog = find('dialog#platform-invoice-create-dialog[data-native-create-dialog][data-create-bound=true]');
            const dormant = listing && dialog && !dialog.open;
            const form = listing ? dialog?.querySelector(':scope > form#invoiceForm') : find(':scope > form#invoiceForm');
            const picker = id => 'select#' + id + '[name=clinic_id]:not([data-studio-local-picker]),'
                + '.studio-combobox > input#' + id + '-search[role=combobox]';
            if (listing) {
                check(dialog && direct(find('.page-title-row > a[data-native-create=platform-invoice-create-dialog]'
                    + '[href="' + base + 'invoices/create"]')) && directControls(find('.platform-invoice-filters'),
                    [picker('billing-clinic'), '#billing-status', '#billing-from', '#billing-to', 'button[type=submit]']),
                    'direct platform invoice creation and filters');
                const records = all('#platform-invoices tbody tr');
                check(records.length ? directControls(find('.platform-billing-tools'), ['[data-billing-export]', '[data-billing-print]'])
                    && records.every(row => {
                        const link = row.querySelector('td:first-child a[href]');
                        return direct(link) && link.origin === location.origin && /^\/controlplane\/invoices\/[1-9]\d*$/.test(link.pathname);
                    }) : exposed(find('.platform-billing-empty')), 'direct platform invoices or empty result');
            }
            // A closed dialog has no rendered boxes. Check its real form and JS-created
            // line controls, then require rendered access in the dialog or full editor.
            const available = node => dormant ? node && !node.closest('details,[hidden],[inert],[aria-hidden=true],:disabled')
                && node.tabIndex >= 0 : direct(node);
            const lines = form?.querySelectorAll('#lineItemsBody > fieldset.platform-invoice-item');
            check(form?.method === 'post' && form.action === base + 'invoices' && lines.length
                && [picker('clinic_id'), '#issue_date', '#due_date', '#currency', '#taxPercentage', 'button[data-line-add]',
                    'button.primary[type=submit]', listing ? 'footer button[data-native-close]' : 'a[data-form-cancel]']
                    .every(selector => available(form.querySelector(selector)))
                && Array.from(lines).every(line => ['description','quantity','unit_price'].every(field =>
                    available(line.querySelector('input[data-line-field=' + field + ']')))), 'direct platform invoice fields and save');
            check(platformPanel(form?.querySelector('.platform-invoice-compose-main > details.platform-compose-notes'),
                ['notes','private_notes'].map(key => ':scope > .form-grid > .form-field > textarea#' + key + '[name=' + key + ']'),
                dormant), 'only optional platform invoice notes');
        }

        if (/^\/controlplane\/invoices\/[1-9]\d*$/.test(path)) {
            const quick = find('.platform-invoice-identity-card .platform-billing-quick');
            check(directControls(find('.platform-billing-actions'), ['a[href]', 'button[data-billing-print]'])
                && exposed(find('.platform-invoice-metrics')) && direct(quick?.querySelector('a[href="#invoice-payments"]'))
                && exposed(find('#invoice-payments h2')), 'direct platform invoice totals, print and history');
            const payment = find('#receive-payment > form[data-billing-payment]');
            const pay = quick?.querySelector('a[href="#payment-amount"]');
            if (payment || pay) {
                check(direct(pay) && payment?.method === 'post' && new URL(payment.action).origin === location.origin
                    && new URL(payment.action).pathname === path + '/mark-paid'
                    && directControls(payment, ['#payment-amount[required]', '#payment-method[required]', '#payment-reference',
                        'button[data-use-due]', 'button[type=submit][data-billing-review=payment]']), 'direct platform payment review');
                check(platformPanel(payment?.querySelector(':scope > details.platform-compose-notes'),
                    [':scope > textarea#payment-notes[name=payment_notes]']), 'only optional platform payment notes');
            }
            for (const item of all('#invoice-payments .platform-payment-list > li[id^=platform-payment-]')) {
                const notes = item.querySelector(':scope > details.platform-billing-private:has(> p[dir=auto])');
                if (notes) check(platformPanel(notes) && exposed(item.querySelector('time')), 'reference-only payment notes');
            }
            const panel = find('.platform-invoice-sidebar > details.form-section');
            const actions = [];
            for (const key of ['email','delete']) {
                const form = ':scope > form[method=post]' + (key === 'delete' ? '#invoice-delete' : ':not([id])');
                const action = panel?.querySelector(form);
                if (!action && key === 'delete') continue;
                if (!action || new URL(action.action).origin !== location.origin || new URL(action.action).pathname !== path + '/' + key) {
                    check(false, 'platform invoice secondary action destination');
                    continue;
                }
                actions.push(form, form + ' > ' + hidden(csrf), form + ' > button[type=submit][data-billing-review=' + key + ']');
                if (key === 'delete') actions.push(form + ' > ' + hidden('invoice_review'));
            }
            check(platformPanel(panel, actions), 'only email log and permitted invoice deletion');
        }

        if (path === '/controlplane/whatsapp' && tab === 'send') {
            const form = find('#pane-send #messaging-test-form');
            if (form) {
                const mode = form.querySelector('#message-send_mode')?.value;
                const source = form.querySelector('#message-template_source')?.value;
                const custom = mode === 'template' && ['explicit','fallback'].includes(source);
                const manual = form.querySelector('.messaging-fields > details[data-show=custom]');
                const json = manual?.querySelector('textarea#message-template_components_json');
                const fields = ['#message-target_number[required]', '#message-send_mode', '.messaging-actions a[href]',
                    '.messaging-actions button[type=submit]'];
                if (mode === 'text') fields.push('#message-message[required]');
                if (mode === 'template') {
                    fields.push('#message-template_source');
                    if (source === 'explicit') fields.push('#message-template_name[required]', '#message-template_language');
                    if (source === 'trigger_template') fields.push('#message-trigger_key[required]');
                    if (!custom || !json?.value.trim()) fields.push('#message-template_body_params');
                }
                check(form.method === 'post' && form.action === base + 'whatsapp/review-test'
                    && (params.has('clinic_id') ? exposed(form.querySelector('#message-clinic_id strong'))
                        : direct(form.querySelector('select#message-clinic_id[required]')))
                    && ['text','template'].includes(mode) && directControls(form, fields), 'direct test message and review');
                check(manual?.hidden === !custom && json?.disabled === !custom
                    && platformPanel(manual, [':scope > textarea#message-template_components_json[name=template_components_json]'],
                        !custom), 'only mode-specific manual message components');
            } else {
                check(exposed(find('#pane-send [role=status]')) && direct(find('#pane-send [role=status] + a[href]')),
                    'direct test message unavailable guidance');
            }
        }

        const waSettings = tab === 'whatsapp-templates' || (tab === 'communications' && params.get('subtab') === 'whatsapp-templates');
        const pane = params.get('wa_tab') || 'templates';
        if (path === '/controlplane/settings' && waSettings && ['templates','credentials'].includes(pane)) {
            const section = find('.platform-settings-content > #wa-settings-pane-' + pane);
            const current = find('#settings-sections > #nav-wa-' + pane + '[aria-current=page]');
            check(exposed(section) && current && (direct(current) || direct(find('button#settings-menu[aria-controls=settings-sections]')))
                && direct(find('.page-title-row a[href="' + base + 'whatsapp"]')), 'direct platform messaging navigation');
            const status = panel => {
                const label = panel?.querySelector(':scope > summary > span');
                return shown(label) && label.textContent.trim();
            };
            if (pane === 'credentials') {
                // Check the four status summaries and independent rotation forms without reading any credential.
                for (const key of ['wa_access_token','wa_app_secret','wa_verify_token','wa_phone_number_id']) {
                    const panel = section?.querySelector('.form-section > details.platform-disclosure:has(input#secret-' + key + ')');
                    const password = '.settings-fields > .form-field > .studio-password > ';
                    check(status(panel) && panel.querySelector('form.settings-credential[data-sensitive-settings] > '
                        + hidden('secret_key') + '[value="' + key + '"]')
                        && platformPanel(panel, post('whatsapp/rotate-secret', ['secret_key'], [
                            password + 'input#secret-' + key + '[name=new_value][type=password][autocomplete=new-password][required]',
                            password + 'button.studio-password-toggle[type=button][aria-controls=secret-' + key + '][aria-label]',
                            '.settings-fields > .form-field > input#note-' + key + '[name=rotation_note]'
                        ], 'button.secondary[type=submit]')), 'credential status and isolated rotation');
                }
            } else {
                const form = section?.querySelector(':scope > form.settings-form[data-settings-form]');
                check(form?.method === 'post' && form.action === base + 'settings/whatsapp-templates'
                    && form.querySelector('input[type=hidden][name=wa_section][value=templates]')
                    && direct(form.querySelector('.settings-save > button.primary[type=submit]')), 'direct shared template save');
                const editor = key => form?.querySelector(':scope > .form-section > details.platform-disclosure#wa-template-editor-' + key);
                const field = ':scope > .settings-fields > .form-field > ';
                check(platformPanel(editor('fallback'), [field + 'input#wa-fallback-name[name="fallback_template[name]"]',
                    field + 'textarea#wa-fallback-body[name="fallback_template[reference_body_text]"]']), 'only fallback template fields');
                for (const key of ['appointment_reminder','appointment_confirmation','follow_up','no_show_follow_up','payment_reminder']) {
                    const panel = editor(key);
                    const controls = ['name','header_param_key','reference_header_text','body_param_keys','reference_body_text',
                        'button_type','button_index','button_param_key','reference_button_text'].map(name => {
                        const tag = name === 'button_type' ? 'select' : name === 'reference_body_text' ? 'textarea' : 'input[type=text]';
                        return field + tag + '#wa-' + key + '-' + name + '[name="trigger_templates[' + key + '][' + name + ']"]';
                    });
                    // Only passive variables and sample wording can sit one level deeper.
                    const help = [':scope > details.settings-context:has(> dl > dt > code)'];
                    const sample = field + 'textarea#wa-' + key + '-reference_body_text + details:has(> p[dir=rtl])';
                    if (panel?.querySelector(sample)) help.push(sample);
                    check(status(panel) && (location.hash !== '#' + panel.id || panel.open)
                        && help.every(selector => platformPanel(panel.querySelector(selector), [], !panel.open))
                        && platformPanel(panel, [...controls, ...help]), 'named template editor, readiness and reference-only help');
                }
            }
        }
    }
    // Only the read-only fact list can collapse. Granting access must be direct.
    if (/^\/users\/\d+$/.test(location.pathname)) {
        allowPanel('main details.staff-account-info:has(> dl.account-facts > div > dt)');
        for (const form of all('main form:has(input[name=doctor_action][value=grant])')) {
            check(direct(form.querySelector('button[type=submit]')), 'direct doctor login action');
        }
    }
    if (location.pathname === '/settings' && params.get('tab') === 'hours') {
        const row = ':scope > form[data-settings-form][method=post][action$="/settings/rooms"]'
            + ':has(> input[type=hidden][name=room_action][value=preference])'
            + ':has(> input[type=hidden][name=doctor_id]):has(select[name=room_id])';
        allowPanel('main #clinic-doctors > details:has(input[name=room_action][value=preference])',
            [], [row, row + ' > input[type=hidden]', row + ' > .form-field > select[name=room_id]',
                row + ' > button[type=submit]'].join(','));
    }
    check(all('main details').every(panel => secondary.has(panel)), 'no concealed workflows');
    for (const select of all('#clinical-size,#directory-size,#money-length,#stock-size,#records-size')) {
        check(select.value === '100', 'default page size');
    }
    // Delivery retries are record actions and the clinical alert refresh is always available.
    for (const retry of all('[id$="-retry"],[data-records-retry],.money-retry,.money-stats-retry,.notification-retry,'
        + '[data-directory-retry],[data-doctor-retry],[data-report-retry],[data-email-retry],button[data-retry],#calendar-fallback')) {
        check(!retry.getClientRects().length, 'visible retry');
    }
    const rows = all('tbody tr');
    if (['/patients', '/treatments', '/finance', '/examinations'].includes(location.pathname)) {
        check(rows.length > 0 && rows.some(row => row.querySelector('button,a')), 'actionable records');
    }
    if (location.pathname === '/settings') {
        check(all('.settings-navigation [aria-current="page"]').length === 1, 'one active setting');
        check(!document.querySelector('.settings-subnavigation'), 'single navigation');
    }
    if (location.pathname === '/finance/reports') {
        for (const series of all('main .analysis-monthly-series').filter(shown)) {
            check(series.scrollWidth <= series.clientWidth + 1 && all(':scope > a.analysis-detail', series).every(row =>
                row.offsetHeight <= series.clientHeight && direct(row)
                && all(':scope > span:first-child, :scope > strong', row).every(field => field.scrollWidth <= field.clientWidth + 1)),
            'monthly collections rows fit the chart');
        }
    }
    if (location.pathname === '/finance/statements' && !location.search.includes('date=')) {
        check(all('input[type=date]').every(field => !field.value), 'all history');
    }
    const luminance = color => {
        const channels = color.match(/[\d.]+/g).slice(0, 3).map(n => Number(n) / 255)
            .map(n => n <= .04045 ? n / 12.92 : ((n + .055) / 1.055) ** 2.4);
        return channels[0] * .2126 + channels[1] * .7152 + channels[2] * .0722;
    };
    function contrast(a,b) {
        const x = luminance(a), y = luminance(b);
        return (Math.max(x,y)+.05) / (Math.min(x,y)+.05);
    }
    let checked = 0;
    for (const button of all('.button,.search-trigger,.command-result,.studio-icon-action,.studio-row-menu-trigger')) {
        if (!visible(button) || button.matches(':disabled,[aria-disabled=true]')) continue;
        const style = getComputedStyle(button);
        const fill = style.backgroundColor;
        let parent = button.parentElement;
        while (parent && getComputedStyle(parent).backgroundColor === 'rgba(0, 0, 0, 0)') parent = parent.parentElement;
        const surface = parent && getComputedStyle(parent).backgroundColor;
        if (button.matches('.secondary,.search-trigger,.command-result,.studio-icon-action,.studio-row-menu-trigger')) {
            check(style.borderTopWidth === '0px' && !style.boxShadow.includes('inset'), 'permanent stroke');
            if (matchMedia('(forced-colors: active)').matches) {
                // OS palettes collapse fills to Canvas. Require a visible system edge instead.
                check(style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) >= 1
                    && surface && contrast(style.outlineColor, surface) >= 3, 'system contrast edge');
            } else {
                check(fill.startsWith('rgb(') && (!surface || contrast(fill,surface) >= 1.15),
                    'blended fill ' + button.className + ' on ' + parent?.className + ' ' + fill + ' / ' + surface);
            }
        }
        const background = fill.startsWith('rgb(') ? fill : surface;
        if (!background) continue;
        if (button.textContent.trim()) check(contrast(style.color,background) >= 4.5, 'text contrast');
        const icon = button.querySelector('svg');
        if (icon) check(visible(icon) && icon.getBoundingClientRect().width > 0 && contrast(getComputedStyle(icon).color,background) >= 3, 'icon');
        checked++;
    }
    return {checked, width: innerWidth, locale: ['en','ar'].includes(locale) ? locale : null,
        rows: rows.length, failures: [...new Set(failures)]};
})()
