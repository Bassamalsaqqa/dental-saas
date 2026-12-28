(() => {
'use strict';

document.querySelectorAll('[data-role-form]').forEach(form => {
    if (form.dataset.roleMode === 'create' && form.querySelector('#slug')?.type === 'text') {
        const name = form.querySelector('#name');
        const slug = form.querySelector('#slug');
        // A restored or manually entered identifier is deliberate, even if the display name changes.
        let suggest = !slug.value;
        slug.addEventListener('input', () => { suggest = false; });
        form.addEventListener('reset', () => { suggest = !slug.defaultValue; });
        name.addEventListener('input', () => {
            if (!suggest) return;
            slug.value = name.value.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 100);
        });
    }
    form.addEventListener('submit', event => {
        const error = form.querySelector('[data-role-error]');
        error.hidden = true;
        if (form.dataset.roleMode !== 'create' || form.querySelector('[name="permissions[]"]:checked')) return;
        event.preventDefault();
        error.textContent = form.dataset.permissionError;
        error.hidden = false;
        error.scrollIntoView({block: 'center'});
        form.querySelector('[data-permission-module]:not([hidden]) .permission-checkbox:not(:disabled)')?.focus();
    });
});

document.querySelectorAll('[data-password-form]').forEach(form => {
    const password = form.querySelector('[name=new_password]');
    const repeat = form.querySelector('[name=confirm_password]');
    if (!password || !repeat) return;
    const mismatch = document.documentElement.lang === 'ar' ? 'كلمتا المرور غير متطابقتين.' : 'Passwords do not match.';
    const validate = () => repeat.setCustomValidity(password.value !== repeat.value ? mismatch : '');
    password.addEventListener('input', validate);
    repeat.addEventListener('input', validate);
});

function manageConfirmations(dialog) {
    const confirm = dialog.querySelector('[data-management-confirm]');
    const error = dialog.querySelector('[data-management-error]');
    const review = dialog.querySelector('[data-command-review]');
    const typed = dialog.querySelector('#management-typed');
    const prompt = dialog.querySelector('[data-management-prompt]');
    const status = dialog.querySelector('[data-management-pending]');
    const subject = dialog.querySelector('#management-subject');
    const dismiss = dialog.querySelectorAll('[data-close]');
    const defaultTitle = confirm.textContent;
    let action = null;
    let preparing = null;
    let pending = false;

    function validate() {
        const required = action?.button.dataset.requireTyping;
        confirm.disabled = pending || !action || !!required && typed.value !== required;
    }

    function cancelPreparation() {
        preparing?.button.removeAttribute('aria-busy');
        preparing = null;
    }

    async function open(button) {
        if (pending || dialog.open || button.disabled || button.getAttribute('aria-disabled') === 'true') return;
        const url = new URL(button.dataset.url, location.href);
        if (url.origin !== location.origin || url.username || url.password) return;
        const opener = button.closest('.workspace-action-menu')
            ?.querySelector('.studio-row-menu-trigger,summary,:scope>button') || button;
        const needsSettlement = !!button.dataset.paymentMethod || !!window.StudioSettlement?.scope(url.href);
        const current = {button, opener, url, settlement: null};
        if (needsSettlement) {
            preparing = current;
            button.setAttribute('aria-busy', 'true');
            try {
                current.settlement = await window.StudioSettlement.forUrl(url.href, false, '', button.dataset.allocationReference);
                if (preparing !== current) return;
            } catch {
                if (preparing === current) {
                    window.StudioDialogs?.notice(window.StudioSettlement?.labels?.settlementConflictHelp || dialog.dataset.error);
                }
                return;
            } finally {
                if (preparing === current) cancelPreparation();
            }
            if (!button.isConnected || dialog.open || document.querySelector('dialog[open]')) return;
        }
        action = current;
        const {memberName, memberIdentifier} = button.dataset;
        const visits = dialog.querySelector('[data-member-review-link]');
        if (visits) {
            visits.hidden = true;
            visits.removeAttribute('href');
            if (button.dataset.memberReview) {
                const target = new URL(button.dataset.memberReview, location.href);
                if (target.origin === location.origin) {
                    visits.href = target.href;
                    visits.hidden = false;
                }
            }
        }
        subject.hidden = !memberName;
        subject.querySelector('[data-member-name]').textContent = memberName || '';
        subject.querySelector('[data-member-identifier]').textContent = memberIdentifier || '';
        confirm.textContent = button.textContent.trim() || defaultTitle;
        confirm.classList.toggle('destructive', button.classList.contains('destructive'));
        confirm.classList.toggle('primary', !button.classList.contains('destructive'));
        dialog.querySelector('#management-title').textContent = confirm.textContent;
        dialog.setAttribute('aria-describedby', subject.hidden ? 'management-prompt' : 'management-subject management-prompt');
        typed.closest('.management-typed').hidden = !button.dataset.requireTyping;
        typed.value = '';
        typed.disabled = false;
        prompt.textContent = current.settlement
            ? window.StudioSettlement.describe(current.settlement) + ' · ' + button.dataset.confirm
            : button.dataset.confirm;
        confirm.hidden = false;
        review.hidden = true;
        review.dataset.destination = button.dataset.financeUrl || '';
        error.hidden = true;
        validate();
        dialog.showModal();
        if (button.dataset.requireTyping) typed.focus();
    }

    function requestOptions({button, settlement}) {
        const header = document.querySelector('meta[name="csrf-header"]')?.content || dialog.dataset.csrfHeader;
        const token = document.querySelector('meta[name="csrf-token"]')?.content || dialog.dataset.csrfToken;
        const headers = {...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', Accept:'application/json'};
        if (header && token) headers[header] = token;
        if (button.dataset.recordRevision) headers['X-Record-Revision'] = button.dataset.recordRevision;
        const options = {method: button.dataset.method, headers, credentials:'same-origin', redirect:'error', signal:AbortSignal.timeout(20000)};
        if (button.dataset.encoding === 'form') {
            const body = new FormData();
            body.set(document.querySelector('meta[name="csrf-name"]')?.content || 'csrf_test_name', token || '');
            if (button.dataset.planRevision) body.set('plan_revision', button.dataset.planRevision);
            if (button.dataset.paymentMethod) body.set('payment_method', button.dataset.paymentMethod);
            if (settlement) window.StudioSettlement.fields(body, settlement);
            options.body = body;
        } else {
            headers['Content-Type'] = 'application/json';
            const fields = {};
            if (button.dataset.status !== undefined) fields.status = Number(button.dataset.status);
            if (settlement) window.StudioSettlement.fields(fields, settlement);
            if (Object.keys(fields).length) options.body = JSON.stringify(fields);
        }
        return options;
    }

    function showError(message) {
        error.textContent = message;
        error.hidden = false;
        error.focus();
    }

    // Delegation also covers a doctor panel loaded after the initial page.
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-management-action]');
        if (button && preparing?.button === button) return;
        cancelPreparation();
        if (button) open(button);
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' || event.key === 'Tab') cancelPreparation();
    });
    window.addEventListener('pagehide', cancelPreparation);
    typed.addEventListener('input', validate);
    for (const type of ['cancel', 'studio:request-close']) {
        dialog.addEventListener(type, event => { if (pending) event.preventDefault(); });
    }
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        window.StudioReturnFocus(dialog, action?.opener);
        action = null;
    });
    confirm.addEventListener('click', async () => {
        if (!action || pending || confirm.disabled) return;
        const current = action;
        pending = true;
        typed.disabled = true;
        confirm.disabled = true;
        dismiss.forEach(button => { button.disabled = true; });
        status.hidden = false;
        status.focus();
        dialog.setAttribute('aria-busy', 'true');
        error.hidden = true;
        try {
            const response = await fetch(current.url, requestOptions(current));
            const data = await response.json();
            if (response.redirected) throw Error();
            const denial = window.StudioAccessMessage(dialog, response.status, data);
            if (denial) {
                review.hidden = false;
                confirm.hidden = true;
                current.button.setAttribute('aria-disabled', 'true');
                showError(denial);
                return;
            }
            if (typeof data?.success !== 'boolean') throw Error();
            if (data.csrf_token) {
                window.refreshCsrfToken?.(data.csrf_token);
                const meta = document.querySelector('meta[name="csrf-token"]');
                if (meta) meta.content = data.csrf_token;
                dialog.dataset.csrfToken = data.csrf_token;
            }
            if (response.ok && data.success) {
                window.StudioCommand.review();
                return;
            }
            if (current.settlement || data.requires_review) {
                current.button.setAttribute('aria-disabled', 'true');
                review.hidden = false;
                confirm.hidden = true;
            }
            showError(data.message || dialog.dataset.error);
        } catch {
            // A missing reply cannot prove that the server did nothing.
            current.button.setAttribute('aria-disabled', 'true');
            review.hidden = false;
            confirm.hidden = true;
            showError(current.settlement ? dialog.dataset.unconfirmed : dialog.dataset.unknown);
        } finally {
            pending = false;
            status.hidden = true;
            dismiss.forEach(button => { button.disabled = false; });
            dialog.removeAttribute('aria-busy');
        }
        // A definitive rejection can be corrected. A settlement always needs new context.
        if (current.settlement) current.button.disabled = true;
        else if (review.hidden && !confirm.hidden) {
            typed.disabled = false;
            validate();
        }
    });
}

const managementDialog = document.getElementById('management-confirm');
if (managementDialog) manageConfirmations(managementDialog);

document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0
        || event.target.closest('a,button,input,select,textarea,label,summary,[popover]') || String(getSelection()).length) return;
    const row = event.target.closest('.staff-row,[data-platform-row]');
    const link = row?.querySelector('a.staff-primary,a.platform-primary');
    if (!link) return;
    if (event.ctrlKey || event.metaKey) window.open(link.href, '_blank', 'noopener');
    else location.assign(link.href);
});

document.querySelectorAll('[data-role-access]').forEach(panel => {
    const form = panel.closest('form');
    const primary = form.querySelector('select[name="role"],select[name="role_id"]');
    const roles = JSON.parse(panel.dataset.roleAccess);
    const summary = panel.querySelector('[data-access-summary]');
    const extras = panel.querySelectorAll('input[type="checkbox"]');
    const comparison = panel.querySelector('[data-role-comparison]');
    function grants(id, duties) {
        const role = roles[id];
        const result = {...role?.access};
        for (const duty of duties) {
            if (role && String(duty) !== id && roles[duty]?.extra) {
                Object.assign(result, roles[duty][role.doctor ? 'forDoctor' : 'forStaff']);
            }
        }
        return result;
    }
    const saved = comparison && JSON.parse(comparison.dataset.currentGrants);
    function difference(selector, from, against) {
        const output = comparison.querySelector(selector);
        const labels = Object.keys(from).filter(key => !Object.hasOwn(against, key)).map(key => from[key]);
        output.textContent = labels.join(' • ');
        output.parentElement.hidden = !labels.length;
    }
    function sync() {
        const role = roles[primary.value];
        panel.querySelector('[data-doctor-limit]').hidden = !role?.doctor;
        extras.forEach(box => {
            box.disabled = box.value === primary.value;
            box.closest('label').hidden = box.disabled;
            if (box.disabled) box.checked = false;
        });
        const access = grants(primary.value, Array.from(extras).filter(box => box.checked).map(box => box.value));
        if (saved) {
            comparison.hidden = !role;
            difference('[data-role-added]', access, saved);
            difference('[data-role-removed]', saved, access);
        }
        const help = panel.querySelector('[data-extra-help]');
        if (help) {
            help.hidden = !Array.from(extras).some(box => !box.disabled);
            panel.querySelector('[data-extra-empty]').hidden = !help.hidden;
        }
        summary.textContent = Object.values(access).join(' • ') || summary.dataset.empty;
    }
    primary.addEventListener('change', () => {
        if (!roles[primary.value]) return;
        primary.removeAttribute('aria-invalid');
        primary.removeAttribute('aria-describedby');
        form.querySelector('#role-error')?.remove();
        const item = (form.closest('dialog') || document).querySelector('[role="alert"] a[href="#role"]')?.closest('li');
        const notice = item?.closest('[role="alert"]');
        item?.remove();
        if (notice && !notice.querySelector('li,p')) notice.hidden = true;
    });
    form.addEventListener('change', sync);
    form.addEventListener('reset', () => requestAnimationFrame(sync));
    sync();
});

document.querySelectorAll('[data-role-duties]').forEach(note => {
    const select = note.parentElement.querySelector('select');
    const duties = JSON.parse(note.dataset.roleDuties);
    const sync = () => { note.textContent = duties[select.value] || ''; };
    select.addEventListener('change', sync);
    select.form.addEventListener('reset', () => requestAnimationFrame(sync));
    sync();
});

document.querySelectorAll('[data-doctor-login]').forEach(toggle => {
    const fields = toggle.form.querySelector('[data-login-fields]');
    const sync = () => {
        fields.hidden = !toggle.checked;
        fields.querySelectorAll('input').forEach(input => { input.disabled = !toggle.checked; });
    };
    toggle.addEventListener('change', sync);
    sync();
});
})();
