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
    const noPhone = form.querySelector('[name="no_phone"]');
    const first = form.querySelector('[name="first_name"]');
    const last = form.querySelector('[name="last_name"]');
    function lookup() {
        if (!noPhone?.checked) return /^\d{9,15}$/.test(phone.value) ? phone.value : '';
        const given = first?.value.trim() || '';
        const family = last?.value.trim() || '';
        return given.length >= 2 && family.length >= 2 ? given + ' ' + family : '';
    }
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
            if (request !== pending || number !== lookup() || form.hidden) return;
            const keepResultsPosition = keepPosition();
            status.textContent = rows.length ? panel.dataset.matches : panel.dataset.empty;
            choices.replaceChildren(...rows.map(candidate));
            prev.hidden = page <= 1;
            next.hidden = !more;
            if (rows.length && !noPhone?.checked) {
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
        const number = lookup();
        if (number) timer = setTimeout(() => search(number, 1), 230);
    }
    document.addEventListener('studio:retire-patient-choices', reset);
    phone.addEventListener('input', schedule);
    noPhone?.addEventListener('change', schedule);
    for (const field of [first, last]) {
        field?.addEventListener('input', () => { if (noPhone?.checked) schedule(); });
    }
    phone.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' && choices.firstElementChild) {
            event.preventDefault();
            choices.firstElementChild.focus();
        }
    });
    prev.addEventListener('click', () => search(lookup(), Math.max(1,page - 1), true));
    next.addEventListener('click', () => search(lookup(), page + 1, true));
    retry.addEventListener('click', () => search(lookup(), page, true));
    form.addEventListener('reset', reset);
    if (dialog) {
        form.addEventListener('studio:patient-saving', () => {
            if (!timer && !pending) return;
            const requestedPage = timer ? 1 : page;
            reset();
            interrupted = {number:lookup(), page:requestedPage};
        });
        form.addEventListener('studio:patient-rejected', () => {
            if (!dialog.open || form.hidden || !interrupted || interrupted.number !== lookup()) return;
            // Resume only the read. Never replay a save or check the acknowledgement.
            search(interrupted.number, interrupted.page);
        });
    } else {
        form.addEventListener('submit', stop);
    }
    dialog?.addEventListener('close', () => { if (!dialog.open) reset(); });
    if (!dialog && lookup()) schedule();
}

function resolveErrorControl(form, key) {
    if (!form || !key) return null;
    const bracketKey = key.replace(/\.([^.]+)/g, '[$1]');
    const field = Array.from(form.elements).find(node =>
        node.type !== 'hidden' && !node.disabled && !node.matches(':disabled')
        && (node.id === key || node.name === key || node.name === bracketKey));
    if (!field) return null;
    return field.closest('.studio-combobox')?.querySelector('[role=combobox]') || field;
}

function isRevealableControl(form, control) {
    if (!control || !form.contains(control) || control.type === 'hidden'
        || control.disabled || control.matches(':disabled')) return false;
    if (control.getClientRects().length > 0) return true;
    for (let node = control; node && node !== form; node = node.parentElement) {
        if (node.id === 'optionalSection' && form.querySelector('#optionalEnabled')) continue;
        if (node.tagName === 'DETAILS') continue;
        if (node.hidden || node.classList.contains('hidden')
            || getComputedStyle(node).display === 'none') return false;
    }
    return true;
}

function revealControl(form, control) {
    if (control.closest('#optionalSection')) {
        const toggle = form.querySelector('#optionalEnabled');
        if (toggle) {
            const expanded = toggle.type === 'checkbox'
                ? toggle.checked
                : toggle.getAttribute('aria-expanded') === 'true';
            if (!expanded) toggle.click();
        }
    }
    for (let node = control.parentElement; node && node !== form; node = node.parentElement) {
        if (node.tagName === 'DETAILS' && !node.open) node.open = true;
    }
}

function keepControlClear(form, target) {
    if (!target || !target.isConnected || !form.contains(target) || document.activeElement !== target) return;
    if (target.closest('.task-actions')) return;
    const boundsEl = (target.offsetWidth <= 2 && target.offsetHeight <= 2 && target.closest('label')) ? target.closest('label') : target;
    const fieldError = target.id ? form.querySelector('#' + CSS.escape(target.id + '-error')) : null;
    const wrapError = target.closest('.form-field')?.querySelector('.field-error');
    const errEl = (fieldError && fieldError.getClientRects().length) ? fieldError
        : (wrapError && wrapError.getClientRects().length) ? wrapError : null;
    const pad = 10;
    const dialog = form.closest('dialog, [role="dialog"]');
    if (dialog) {
        const dlgHeader = dialog.querySelector(':scope > header, .patient-create-modal__panel > div:first-child');
        const dlgFooter = dialog.querySelector('form > footer, .patient-create-modal__panel > div:last-child');
        if (dlgHeader?.contains(target) || dlgFooter?.contains(target)) return;
        let scroller = null;
        for (let node = target.parentElement; node; node = node.parentElement) {
            if (['auto', 'scroll', 'overlay'].includes(getComputedStyle(node).overflowY)
                && node.scrollHeight > node.clientHeight) {
                scroller = node;
                break;
            }
            if (node === dialog) break;
        }
        if (!scroller) return;
        const sRect = scroller.getBoundingClientRect();
        const topBound = scroller === dialog ? Math.max(0, sRect.top) : sRect.top;
        const bottomBound = scroller === dialog ? Math.min(innerHeight, sRect.bottom) : sRect.bottom;
        const fr = boundsEl.getBoundingClientRect();
        if (!fr.height) return;
        const frBottom = errEl ? Math.max(fr.bottom, errEl.getBoundingClientRect().bottom) : fr.bottom;
        if (frBottom + pad > bottomBound) {
            const distance = Math.min(frBottom + pad - bottomBound, fr.top - topBound - pad);
            if (distance > 0) scroller.scrollTop += Math.ceil(distance);
        } else if (fr.top - pad < topBound) {
            const up = topBound - (fr.top - pad);
            if (up > 0) scroller.scrollTop -= Math.ceil(up);
        }
        return;
    }
    const canvas = form.closest('.canvas');
    const scrolls = Boolean(canvas && ['auto', 'scroll'].includes(getComputedStyle(canvas).overflowY)
        && canvas.scrollHeight > canvas.clientHeight);
    let topBound = scrolls ? Math.max(0, canvas.getBoundingClientRect().top) : 0;
    const banner = document.querySelector('[data-studio-impersonation], .studio-security-banner');
    if (banner && banner.getClientRects().length) {
        const bRect = banner.getBoundingClientRect();
        const bPos = getComputedStyle(banner).position;
        if ((bPos === 'sticky' || bPos === 'fixed') && bRect.height > 0
            && bRect.bottom > topBound && bRect.top <= topBound + 1) {
            topBound = Math.max(topBound, bRect.bottom);
        }
    }
    let bottomBound = scrolls ? Math.min(innerHeight, canvas.getBoundingClientRect().bottom) : innerHeight;
    const dock = document.querySelector('.with-dock .navigation');
    if (dock && getComputedStyle(dock).position === 'fixed') {
        const dRect = dock.getBoundingClientRect();
        if (dRect.height > 0 && dRect.top < bottomBound) bottomBound = Math.min(bottomBound, dRect.top);
    }
    const footer = form.querySelector(':scope > .task-actions');
    if (footer && getComputedStyle(footer).position === 'sticky') {
        const fRect = footer.getBoundingClientRect();
        if (fRect.height > 0 && fRect.top < bottomBound && fRect.bottom > topBound) {
            bottomBound = Math.min(bottomBound, fRect.top);
        }
    }
    const fr = boundsEl.getBoundingClientRect();
    if (!fr.height) return;
    const frBottom = errEl ? Math.max(fr.bottom, errEl.getBoundingClientRect().bottom) : fr.bottom;
    const scroller = scrolls ? canvas : window;
    if (frBottom + pad > bottomBound) {
        const distance = Math.min(frBottom + pad - bottomBound, fr.top - topBound - pad);
        if (distance > 0) scroller.scrollBy({top: Math.ceil(distance), behavior: 'instant'});
    } else if (fr.top - pad < topBound) {
        const up = topBound - (fr.top - pad);
        if (up > 0) scroller.scrollBy({top: -Math.ceil(up), behavior: 'instant'});
    }
}

function orderSummaryAndFindFirstInvalid(form, summary) {
    const candidates = [];
    const seen = new Set();
    const addCandidate = (control) => {
        if (!control || seen.has(control)) return;
        seen.add(control);
        candidates.push(control);
    };
    const list = summary?.querySelector('ul');
    if (list) {
        const entries = Array.from(list.children).map((li, index) => {
            const link = li.querySelector('a[href^="#"]');
            if (!link) return {li, control: null, index};
            let key = '';
            try { key = decodeURIComponent(link.getAttribute('href').slice(1)); } catch { return {li, control: null, index}; }
            const control = resolveErrorControl(form, key);
            if (control) addCandidate(control);
            return {li, control, index};
        });
        const sorted = [...entries].sort((a, b) => {
            if (a.control && b.control && a.control !== b.control) {
                return (a.control.compareDocumentPosition(b.control) & Node.DOCUMENT_POSITION_FOLLOWING) ? -1 : 1;
            }
            if (a.control && !b.control) return -1;
            if (!a.control && b.control) return 1;
            return a.index - b.index;
        });
        if (sorted.some((entry, idx) => entry.li !== entries[idx].li)) {
            list.replaceChildren(...sorted.map(entry => entry.li));
        }
    }
    form.querySelectorAll('[aria-invalid="true"]').forEach(field => {
        const control = field.closest('.studio-combobox')?.querySelector('[role=combobox]') || field;
        addCandidate(control);
    });
    candidates.sort((a, b) => a === b ? 0 : ((a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING) ? -1 : 1));
    return candidates.find(control => isRevealableControl(form, control)) || null;
}

function focusValidationControl(form, summary) {
    const target = orderSummaryAndFindFirstInvalid(form, summary);
    if (!target) return false;
    revealControl(form, target);
    if (!target.getClientRects().length) return false;
    target.focus({preventScroll: true});
    keepControlClear(form, target);
    requestAnimationFrame(() => keepControlClear(form, target));
    return true;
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
    const noPhone = patientForm.querySelector('[name="no_phone"]');
    if (noPhone && phoneInput) {
        const syncPhone = () => {
            noPhone.disabled = phoneInput.value !== '';
            if (noPhone.disabled) noPhone.checked = false;
            phoneInput.required = !noPhone.checked;
        };
        phoneInput.addEventListener('input', syncPhone);
        noPhone.addEventListener('change', syncPhone);
        patientForm.addEventListener('reset', () => queueMicrotask(syncPhone));
        syncPhone();
    }

    const key = patientForm.querySelector('[name="registration_key"]');
    if (key && patientForm.closest('[data-patient-intake-dialog]')) {
        patientForm.addEventListener('studio:patient-rejected', () => {
            const feedback = patientForm.querySelector('[data-create-feedback]');
            if (feedback) focusValidationControl(patientForm, feedback);
        });
    }

    patientForm.addEventListener('focusin', (event) => {
        const target = event.target;
        if (!target.matches?.('input,select,textarea,button,a,summary,[contenteditable],[role=textbox]')) return;
        requestAnimationFrame(() => keepControlClear(patientForm, target));
    });

    function syncOptionalState() {
        if (!optionalToggle || !optionalSection) return;
        const isCheckbox = optionalToggle.type === 'checkbox';
        const open = isCheckbox ? optionalToggle.checked : optionalToggle.getAttribute('aria-expanded') === 'true';
        optionalSection.classList.toggle('hidden', !open);
        if (!isCheckbox && optionalToggle.dataset.show && optionalToggle.dataset.hide) {
            optionalToggle.textContent = open ? optionalToggle.dataset.hide : optionalToggle.dataset.show;
        }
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

    if (optionalToggle) {
        if (optionalToggle.type === 'checkbox') {
            optionalToggle.addEventListener('change', syncOptionalState);
        } else {
            optionalToggle.addEventListener('click', () => {
                optionalToggle.setAttribute('aria-expanded', String(optionalToggle.getAttribute('aria-expanded') !== 'true'));
                syncOptionalState();
            });
        }
    }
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

document.addEventListener('DOMContentLoaded', function () {
    bindPhoneDigits(document.getElementById('profile_edit_phone'));
    window.initPatientCreateForms(document);
    const form = document.querySelector('[data-patient-create-form][data-unsaved-form]');
    const summary = form?.previousElementSibling?.matches('.form-notice--error')
        ? form.previousElementSibling
        : document.querySelector('.patient-registration .form-notice--error');
    if (form && focusValidationControl(form, summary)) {
        return;
    }
    if (!location.hash && document.activeElement === document.body
        && window.matchMedia?.('(pointer:fine)').matches) {
        form?.querySelector('[data-intake-identity] #phone')?.focus({preventScroll:true});
    }
});
})();
