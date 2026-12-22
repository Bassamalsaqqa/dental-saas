(function () {
'use strict';
if (window.initPatientCreateForms) return;

function bindPhoneDigits(phone) {
    if (!phone) return;
    function normalize() {
        const number = window.StudioDigits?.(phone.value) ?? phone.value;
        if (number === phone.value) return;
        const {selectionStart, selectionEnd} = phone;
        phone.value = number;
        phone.setSelectionRange(selectionStart, selectionEnd);
    }
    phone.addEventListener('input', normalize);
    normalize();
}

function bindPhoneSearch(form, phone, confirmation) {
    const panel = form.querySelector('[data-phone-search]');
    if (!panel || !window.StudioPatients || !phone || !confirmation) return;
    const status = panel.querySelector('[role=status]');
    const choices = panel.querySelector('.phone-candidates');
    const prev = panel.querySelector('[data-prev]');
    const next = panel.querySelector('[data-next]');
    const retry = panel.querySelector('[data-retry]');
    const dialog = form.closest('dialog');
    let timer, pending, interrupted, page = 1;

    function stop() {
        clearTimeout(timer);
        timer = null;
        pending?.abort();
        pending = null;
        panel.removeAttribute('aria-busy');
    }
    function reset() {
        stop();
        interrupted = null;
        panel.hidden = true;
        status.textContent = '';
        choices.replaceChildren();
        prev.hidden = next.hidden = retry.hidden = true;
    }

    function candidate(row) {
        const nested = form.hasAttribute('data-select-for-booking');
        const item = document.createElement(nested ? 'button' : 'a');
        const label = window.StudioPatients.identity(row, panel.dataset.noPhone);
        const action = document.createElement('strong');
        if (nested) {
            item.type = 'button';
            action.textContent = panel.dataset.select;
            item.addEventListener('click', () => {
                form.dispatchEvent(new CustomEvent('studio:existing-patient', {
                    detail:{id:Number(row.id), label:label.textContent}
                }));
            });
        } else {
            action.textContent = panel.dataset.open;
            const url = new URL(panel.dataset.file.replace(/\/$/, '') + '/' + row.id, location.origin);
            if (dialog?.dataset.returnContext) url.searchParams.set('return_to', dialog.dataset.returnContext);
            item.href = url.href;
        }
        item.append(label, action);
        return item;
    }
    // A phone lookup may finish after the operator has already reached a later
    // field. Preserve its visual position, including inside a scrolled intake.
    function keepPosition() {
        const active = document.activeElement;
        if (!form.contains(active) || active === phone || panel.contains(active)) return () => {};
        const before = active.getBoundingClientRect();
        if (!before.width || before.bottom <= 0 || before.top >= innerHeight) return () => {};

        // Enlarged text can move scrolling from the form body to the dialog.
        // Stop at the modal so the underlying page stays put.
        const scrollers = [];
        for (let node = active.parentElement; node; node = node.parentElement) {
            if (node === document.scrollingElement) {
                scrollers.push(node);
                break;
            }
            if (['auto', 'scroll', 'overlay'].includes(getComputedStyle(node).overflowY)) {
                const bounds = node.getBoundingClientRect();
                // The operator may have scrolled back to browse the matches.
                if (before.bottom <= bounds.top || before.top >= bounds.bottom) return () => {};
                scrollers.push(node);
            }
            if (node === dialog) break;
        }
        return () => {
            if (active !== document.activeElement || !active.isConnected) return;
            for (const scroller of scrollers) {
                // Measure after layout and any native scroll anchoring or clamping.
                const shift = active.getBoundingClientRect().top - before.top;
                if (Math.abs(shift) <= 1) break;
                if (scroller.scrollHeight > scroller.clientHeight) scroller.scrollTop += shift;
            }
        };
    }

    async function search(number, requestedPage, paging = false) {
        // Paging hides its own trigger. Park focus on the lookup while the replacement loads.
        if (paging) phone.focus({preventScroll:true});
        const keepLoadingPosition = keepPosition();
        reset();
        page = requestedPage;
        const request = pending = new AbortController();
        const timeout = setTimeout(() => request.abort(), 12000);
        panel.hidden = false;
        panel.setAttribute('aria-busy', 'true');
        status.textContent = panel.dataset.loading;
        keepLoadingPosition();
        try {
            const {rows, more} = await window.StudioPatients.find(panel.dataset.url, number, request.signal, page);
            if (request !== pending || number !== phone.value || form.hidden) return;
            const keepResultsPosition = keepPosition();
            status.textContent = rows.length ? panel.dataset.matches : panel.dataset.empty;
            choices.replaceChildren(...rows.map(candidate));
            prev.hidden = page <= 1;
            next.hidden = !more;
            if (rows.length) {
                // This control is an explicit acknowledgement. Editing the number
                // invalidates it. The server still checks the exact submitted phone.
                confirmation.value = number;
                confirmation.closest('[data-shared-phone]').hidden = false;
            }
            keepResultsPosition();
            if (paging && document.activeElement === phone) choices.firstElementChild?.focus();
        } catch (error) {
            if (request !== pending) return;
            const keepErrorPosition = keepPosition();
            status.textContent = error.message === 'denied' ? panel.dataset.denied : panel.dataset.failed;
            retry.hidden = error.message === 'denied';
            keepErrorPosition();
        } finally {
            clearTimeout(timeout);
            if (request === pending) {
                pending = null;
                panel.removeAttribute('aria-busy');
            }
        }
    }
    function schedule() {
        reset();
        const number = phone.value;
        if (/^\d{9,15}$/.test(number)) timer = setTimeout(() => search(number, 1), 230);
    }
    phone.addEventListener('input', schedule);
    phone.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' && choices.firstElementChild) {
            event.preventDefault();
            choices.firstElementChild.focus();
        }
    });
    prev.addEventListener('click', () => search(phone.value, Math.max(1,page - 1), true));
    next.addEventListener('click', () => search(phone.value, page + 1, true));
    retry.addEventListener('click', () => search(phone.value, page, true));
    form.addEventListener('reset', reset);
    if (dialog) {
        form.addEventListener('studio:patient-saving', () => {
            if (!timer && !pending) return;
            const requestedPage = timer ? 1 : page;
            reset();
            interrupted = {number:phone.value, page:requestedPage};
        });
        form.addEventListener('studio:patient-rejected', () => {
            if (!dialog.open || form.hidden || interrupted?.number !== phone.value) return;
            // Resume only the read. Never replay a save or check the acknowledgement.
            search(interrupted.number, interrupted.page);
        });
    } else {
        form.addEventListener('submit', stop);
    }
    dialog?.addEventListener('close', () => { if (!dialog.open) reset(); });
    if (!dialog && phone.value) schedule();
}

window.initPatientCreateForms = function (root) {
    const scope = root || document;
    const patientForms = [];

    if (scope.matches && scope.matches('[data-patient-create-form]')) {
        patientForms.push(scope);
    }

    scope.querySelectorAll?.('[data-patient-create-form]').forEach(function (form) {
        patientForms.push(form);
    });

    patientForms.forEach(function (patientForm) {
    if (!patientForm || patientForm.dataset.patientCreateBound === '1') {
        if (typeof patientForm.__syncPatientCreateForm === 'function') {
            patientForm.__syncPatientCreateForm();
        }
        return;
    }
    patientForm.dataset.patientCreateBound = '1';

    const optionalToggle = patientForm.querySelector('#optionalEnabled');
    const optionalSection = patientForm.querySelector('#optionalSection');
    const genderSelect = patientForm.querySelector('#gender');
    const phoneInput = patientForm.querySelector('#phone');

    bindPhoneDigits(phoneInput);

    const key = patientForm.querySelector('[name="registration_key"]');
    if (key && patientForm.closest('[data-patient-intake-dialog]')) {
        // A reused dialog starts a distinct registration only after a confirmed save.
        document.addEventListener('studio:patient-created', () => {
            if (!patientForm.hidden) return;
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            key.defaultValue = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        });
        patientForm.addEventListener('studio:patient-rejected', () => {
            const first = patientForm.querySelector('[data-create-feedback] a[href^="#"]');
            if (first) first.click();
        });
    }

    function syncOptionalState() {
        if (!optionalToggle || !optionalSection) return;
        const open = optionalToggle.getAttribute('aria-expanded') === 'true';
        optionalSection.classList.toggle('hidden', !open);
        optionalToggle.textContent = open ? optionalToggle.dataset.hide : optionalToggle.dataset.show;
    }

    function syncMedicalAlertToggle(toggle) {
        if (!toggle) {
            return;
        }

        var trackId = toggle.dataset.trackId;
        var dotId = toggle.dataset.dotId;
        var detailTarget = toggle.dataset.detailTarget;
        if (!trackId || !dotId || !detailTarget) {
            return;
        }

        var track = patientForm.querySelector('#' + CSS.escape(trackId));
        var dot = patientForm.querySelector('#' + CSS.escape(dotId));
        var detailWrap = patientForm.querySelector('#' + CSS.escape(detailTarget));

        if (toggle.checked) {
            if (track) {
                track.classList.remove('bg-gray-200');
                track.classList.add('bg-blue-500');
            }
            if (dot) {
                window.applyToggleDotState?.(dot, true);
            }
            if (detailWrap) {
                detailWrap.classList.remove('hidden');
                detailWrap.querySelectorAll('input, textarea, select').forEach(function (field) {
                    field.disabled = false;
                });
            }
        } else {
            if (track) {
                track.classList.remove('bg-blue-500');
                track.classList.add('bg-gray-200');
            }
            if (dot) {
                window.applyToggleDotState?.(dot, false);
            }
            if (detailWrap) {
                detailWrap.classList.add('hidden');
                detailWrap.querySelectorAll('input, textarea, select').forEach(function (field) {
                    field.disabled = true;
                    field.value = '';
                });
            }
        }
    }

    function syncPregnancyVisibility() {
        const pregnancyItems = patientForm.querySelectorAll('[data-pregnancy-only="1"]');
        const gender = (genderSelect?.value || '').toLowerCase();
        const showPregnancy = gender === '' || gender === 'female';

        pregnancyItems.forEach(function (item) {
            const toggle = item.querySelector('.medical-alert-toggle');
            const hiddenInputs = item.querySelectorAll('input[type="hidden"]');
            const detailInputs = item.querySelectorAll('[data-medical-alert-detail-wrap] input, [data-medical-alert-detail-wrap] textarea');

            if (showPregnancy) {
                item.classList.remove('hidden');
                if (toggle) {
                    toggle.disabled = false;
                }
                hiddenInputs.forEach(function (input) { input.disabled = false; });
                syncMedicalAlertToggle(toggle);
                return;
            }

            item.classList.add('hidden');
            if (toggle) {
                toggle.disabled = true;
            }
            hiddenInputs.forEach(function (input) { input.disabled = true; });
            detailInputs.forEach(function (input) {
                input.disabled = true;
            });
        });
    }

    optionalToggle?.addEventListener('click', () => {
        optionalToggle.setAttribute('aria-expanded', String(optionalToggle.getAttribute('aria-expanded') !== 'true'));
        syncOptionalState();
    });
    syncOptionalState();

    const confirmation = patientForm.querySelector('[name="confirm_shared_phone"]');
    if (confirmation) {
        const clearSharedPhone = () => {
            const summary = patientForm.querySelector('[data-create-feedback]') ||
                patientForm.previousElementSibling?.closest('[aria-labelledby="form-error-title"]');
            const warning = summary?.querySelector('a[href="#confirm_shared_phone"]');
            if (warning) {
                warning.closest('li').remove();
                if (!summary.querySelector('li')) summary.hidden = true;
                confirmation.removeAttribute('aria-invalid');
                confirmation.removeAttribute('aria-describedby');
            }
            confirmation.checked = false;
            confirmation.closest('[data-shared-phone]').hidden = true;
        };
        phoneInput.addEventListener('input', clearSharedPhone);
        patientForm.addEventListener('reset', clearSharedPhone);
    }
    bindPhoneSearch(patientForm, phoneInput, confirmation);

    patientForm.querySelectorAll('.medical-alert-toggle').forEach(function (toggle) {
        toggle.addEventListener('change', function () {
            syncMedicalAlertToggle(toggle);
        });
        syncMedicalAlertToggle(toggle);
    });

    genderSelect?.addEventListener('change', syncPregnancyVisibility);
    if (window.jQuery && genderSelect) {
        window.jQuery(genderSelect).on('select2:select select2:clear change.select2', syncPregnancyVisibility);
    }
    patientForm.__syncPatientCreateForm = function () {
        syncOptionalState();
        patientForm.querySelectorAll('.medical-alert-toggle').forEach(function (toggle) {
            syncMedicalAlertToggle(toggle);
        });
        syncPregnancyVisibility();
    };
    patientForm.__syncPatientCreateForm();
    });
};

// A restored page may belong to a different operator or clinic. Keep private
// content covered until the same permission-protected endpoint confirms it.
function guardPatientContext() {
    const meta = document.querySelector('meta[name="studio-context"]');
    const form = document.querySelector('[data-patient-create-form]');
    const path = document.querySelector('[data-patient-context-url]')?.dataset.patientContextUrl
        || form?.action.replace(/\/store$/, '/create').replace(/\/update$/, '/edit');
    if (!meta?.content || !path) return;
    const target = new URL(path, location.href);
    if (target.origin !== location.origin) return;
    target.searchParams.set('verify_context', '1');
    let generation = 0;
    let fallback;
    function conceal() {
        ++generation;
        document.body.style.visibility = 'hidden';
        fallback?.remove();
    }
    async function verify() {
        const current = ++generation;
        let denied = false;
        try {
            const response = await fetch(target, {
                headers: {'X-Studio-Context': meta.content, 'X-Requested-With': 'XMLHttpRequest'},
                credentials: 'same-origin', cache: 'no-store', redirect: 'manual', signal: AbortSignal.timeout(10000)
            });
            denied = response.type === 'opaqueredirect' || [401,403,404].includes(response.status);
            if (response.ok) {
                const result = await response.json();
                if (current !== generation) return;
                if (result.context === meta.content) {
                    document.body.style.visibility = '';
                    return;
                }
                denied = true;
            }
        } catch {}
        if (current !== generation) return;
        // Retry only the read on a network failure. A changed session requires
        // a fresh page, even when the operator cancels the browser leave prompt.
        fallback = document.createElement('dialog');
        fallback.className = 'help-dialog';
        fallback.style.visibility = 'visible';
        const button = document.createElement('button');
        button.className = 'button primary';
        button.textContent = meta.dataset.reload;
        if (denied) fallback.append(meta.dataset.context);
        fallback.append(button);
        fallback.addEventListener('cancel', event => event.preventDefault());
        button.addEventListener('click', () => {
            if (denied) return location.reload();
            fallback.remove();
            verify();
        });
        document.body.append(fallback);
        fallback.showModal();
    }
    window.addEventListener('pagehide', conceal);
    window.addEventListener('pageshow', event => { if (event.persisted) verify(); });
    document.addEventListener('visibilitychange', () => document.hidden ? conceal() : verify());
}

document.addEventListener('DOMContentLoaded', function () {
    bindPhoneDigits(document.getElementById('profile_edit_phone'));
    window.initPatientCreateForms(document);
    guardPatientContext();
    const form = document.querySelector('[data-patient-create-form][data-unsaved-form]');
    const invalid = form?.querySelector('[aria-invalid="true"]')
        || (form?.previousElementSibling?.querySelector('a[href="#confirm_shared_phone"]')
            ? form.querySelector('[name="confirm_shared_phone"]') : null);
    if (invalid) invalid.focus();
    else if (!location.hash && document.activeElement === document.body
        && window.matchMedia?.('(pointer:fine)').matches) {
        const field = form?.querySelector('[data-intake-identity] #phone')
            || document.getElementById('directory-search');
        field?.focus({preventScroll:true});
    }
});
})();
