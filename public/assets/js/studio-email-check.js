/* Account lookup is advisory. Only platform onboarding can link an existing account. */
(() => {
    'use strict';
    const config = document.currentScript.dataset;
    const words = JSON.parse(config.labels);
    const endpoint = new URL(config.endpoint, location.href);
    if (endpoint.origin !== location.origin) return;

    for (const input of document.querySelectorAll('[data-user-email-check]')) {
        const form = input.form;
        const note = form.querySelector(input.dataset.existingNoteTarget);
        const text = note.querySelector('[data-note-text]');
        const retry = note.querySelector('[data-email-retry]');
        const passwords = [...form.querySelectorAll(input.dataset.passwordTargets)];
        const preview = form.elements.reviewed_admin;
        const name = form.elements.admin_name;
        const allowLink = Boolean(preview && words.link);
        const baseDescription = input.getAttribute('aria-describedby') || '';
        if (allowLink) preview.disabled = false;
        let sequence = 0;
        let timer, controller, checked, originalName;

        function report(state, message = '', invalid = false) {
            input.setCustomValidity(invalid ? message : '');
            input.setAttribute('aria-describedby', [baseDescription, message && note.id].filter(Boolean).join(' '));
            note.hidden = !message;
            note.dataset.state = state;
            text.textContent = message;
            retry.hidden = state !== 'failed';
            for (const field of passwords) {
                field.disabled = state === 'existing' || state === 'blocked' || (allowLink && state !== 'new');
                field.required = !field.disabled;
                if (allowLink) field.closest('.platform-onboarding-password').hidden = field.disabled;
                if (state === 'blocked' || state === 'existing') field.value = '';
            }
            form.dispatchEvent(new Event('studio:account-state'));
        }

        function result(payload) {
            if (typeof payload?.exists !== 'boolean') throw Error('Unavailable account check');
            if (!payload.exists) {
                if (preview) preview.value = 'new';
                report('new', words.available);
                return;
            }
            if (!allowLink) {
                report('blocked', payload.in_current_clinic ? words.already : words.restricted, true);
                return;
            }
            if (!Number.isSafeInteger(payload.user_id) || payload.user_id < 1 || typeof payload.name !== 'string') {
                throw Error('Missing account identity');
            }
            if (payload.issue) {
                if (!['SUPERADMIN_FORBIDDEN', 'USER_INACTIVE'].includes(payload.issue)) throw Error('Unavailable user');
                report('blocked', words[payload.issue], true);
                return;
            }
            const resolved = payload.name.trim();
            const details = [words.existing, resolved, '\u2066#' + payload.user_id + '\u2069'];
            if (resolved.length >= 3 && resolved.length <= 100) {
                originalName = name.value;
                name.value = resolved;
                name.readOnly = true;
            }
            if (Array.isArray(payload.memberships) && payload.memberships.length) {
                const list = payload.memberships.map(m => m.clinic_name || words.unknownClinic);
                details.push(words.memberships + ' ' + list.join(document.documentElement.lang === 'ar' ? '، ' : ', '));
            }
            preview.value = String(payload.user_id);
            report('existing', details.filter(Boolean).join(' · ') + '. ' + words.link + ' ' + words.profile);
        }

        async function lookup(email, expected) {
            if (expected !== sequence) return;
            const request = controller = new AbortController();
            const timeout = setTimeout(() => request.abort(), 10000);
            const current = () => expected === sequence && email === input.value.trim();
            try {
                const token = document.querySelector('meta[name=csrf-token]')?.content;
                const header = document.querySelector('meta[name=csrf-header]')?.content;
                if (!token || !header) throw Error('Missing form context');
                const response = await fetch(endpoint, {
                    method:'POST', signal:request.signal, credentials:'same-origin', cache:'no-store', redirect:'error',
                    headers:{...window.StudioHeaders, [header]:token, 'X-Requested-With':'XMLHttpRequest', Accept:'application/json'},
                    body:new URLSearchParams({email}),
                });
                const payload = await response.json();
                if (response.status === 422 && payload?.error?.code === 'invalid_email') {
                    if (current()) {
                        report('invalid', words.invalid, true);
                        checked = email;
                    }
                    return;
                }
                if (!response.ok) throw Error('Account lookup failed');
                if (current()) {
                    result(payload);
                    checked = email;
                    // A recovered form can resolve an existing name after DOMContentLoaded.
                    form.dispatchEvent(new Event('studio:initial-values-ready'));
                }
            } catch {
                if (current()) report('failed', words.failed, true);
            } finally {
                clearTimeout(timeout);
                if (controller === request) controller = null;
            }
        }

        function changed(immediate = false) {
            const email = input.value.trim();
            clearTimeout(timer);
            ++sequence;
            controller?.abort();
            if (allowLink && preview.value === 'new' && email !== checked) {
                for (const field of passwords) field.value = '';
            }
            checked = null;
            if (originalName !== undefined) {
                name.readOnly = false;
                name.value = originalName;
                originalName = undefined;
            }
            if (preview) preview.value = '';
            input.setCustomValidity('');
            if (!email || input.validity.typeMismatch) {
                report('idle');
                return;
            }
            report('checking', words.checking, true);
            const expected = sequence;
            timer = setTimeout(() => lookup(email, expected), immediate ? 0 : 350);
        }
        input.addEventListener('input', () => changed());
        input.addEventListener('change', () => {
            if (checked !== input.value.trim() && !controller) changed(true);
        });
        retry.addEventListener('click', () => {
            input.focus();
            changed(true);
        });
        form.addEventListener('reset', () => {
            originalName = undefined;
            if (name) name.readOnly = false;
            queueMicrotask(() => changed());
        });
        form.addEventListener('submit', event => {
            if (checked === input.value.trim()) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            changed(true);
            input.focus();
        }, true);
        changed();
    }
})();
