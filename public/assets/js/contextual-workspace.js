(function () {
    function setOptions(select, options, disabled = false) {
        if (!select) return;
        select.disabled = Boolean(disabled);
        select.replaceChildren();
        options.forEach((item) => {
            const option = document.createElement('option');
            option.value = item.value || '';
            option.textContent = item.label || '';
            if (item.disabled) option.disabled = true;
            select.appendChild(option);
        });
        if (window.jQuery && window.jQuery(select).data('select2')) {
            window.jQuery(select).trigger('change.select2');
        }
    }

    function normalizeAppointmentTime(value) {
        const raw = String(value || '').trim();
        const match = raw.match(/^((?:[01]\d|2[0-3]):[0-5]\d)(?::00)?$/);
        return match ? match[1] : '';
    }

    function applyPendingAppointmentTime(wrap, timeSelect) {
        const pendingTime = normalizeAppointmentTime(wrap?.dataset?.prefillAppointmentTime || '');
        if (!pendingTime || !timeSelect) return;

        const matchingOption = Array.from(timeSelect.options || []).find((option) => {
            return normalizeAppointmentTime(option.value) === pendingTime;
        });
        if (!matchingOption) return;

        timeSelect.value = matchingOption.value;
        delete wrap.dataset.prefillAppointmentTime;
        if (window.jQuery && window.jQuery(timeSelect).data('select2')) {
            window.jQuery(timeSelect).trigger('change.select2');
        } else {
            timeSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function refreshCsrfFromPayload(payload) {
        if (!payload || typeof payload.csrf_token !== 'string' || !payload.csrf_token) {
            return;
        }
        if (window.refreshCsrfToken) {
            window.refreshCsrfToken(payload.csrf_token);
        }
        const name = document.querySelector?.('meta[name=csrf-name]')?.content;
        const meta = document.querySelector?.('meta[name=csrf-token]');
        if (meta) {
            meta.content = payload.csrf_token;
        }
        if (name && document.querySelectorAll) {
            document.querySelectorAll('input[type=hidden]').forEach((input) => {
                if (input.name === name) {
                    input.value = payload.csrf_token;
                }
            });
        }
    }

    function normalizeSlotsPayload(payload) {
        refreshCsrfFromPayload(payload);

        if (Array.isArray(payload)) {
            return payload;
        }

        if (payload && Array.isArray(payload.slots)) {
            return payload.slots;
        }

        if (payload && typeof payload === 'object') {
            return Object.values(payload).filter((item) => {
                if (!item || typeof item !== 'object') {
                    return false;
                }

                const hasValue = Object.prototype.hasOwnProperty.call(item, 'value');
                const hasDisplay = Object.prototype.hasOwnProperty.call(item, 'display');
                const hasLabel = Object.prototype.hasOwnProperty.call(item, 'label');
                const hasTime = Object.prototype.hasOwnProperty.call(item, 'time');

                return (hasValue && (hasDisplay || hasLabel)) || (hasTime && hasDisplay);
            });
        }

        return [];
    }

    window.initContextualAppointmentForms = function initContextualAppointmentForms(root) {
        const scope = root || document;
        scope.querySelectorAll('[data-contextual-appointment-form]').forEach((wrap) => {
            if (wrap.dataset.appointmentBound === '1') {
                if (typeof wrap.__loadAppointmentSlots === 'function') {
                    wrap.__loadAppointmentSlots();
                }
                return;
            }
            wrap.dataset.appointmentBound = '1';

            const dateInput = wrap.querySelector('[data-appointment-date]');
            const timeSelect = wrap.querySelector('[data-appointment-time]');
            if (!timeSelect) return; // Create-only staff enter time manually.
            const durationSelect = wrap.querySelector('[data-appointment-duration]');
            const providerSelect = wrap.querySelector('[data-appointment-provider]');
            const roomSelect = wrap.querySelector('[data-appointment-room]');
            const pastHintEl = wrap.querySelector('[data-past-date-hint-output]');
            const slotsUrl = wrap.dataset.slotsUrl || '';
            const labels = {
                validDateFirst: document.documentElement.dir === 'rtl' ? 'أدخل تاريخًا صحيحًا أولًا' : 'Enter a valid date first',
                loading: document.documentElement.dir === 'rtl' ? 'جارٍ تحميل الأوقات...' : 'Loading times...',
                selectTime: document.documentElement.dir === 'rtl' ? 'اختر الوقت' : 'Select time',
                none: document.documentElement.dir === 'rtl' ? 'لا توجد أوقات متاحة' : 'No available times',
                prerequisites: document.documentElement.dir === 'rtl' ? 'اختر الطبيب والغرفة والتاريخ والمدة أولًا' : 'Select doctor, room, date and duration first',
                failed: document.documentElement.dir === 'rtl' ? 'فشل تحميل الأوقات المتاحة' : 'Failed to load available times',
            };

            const feedback = wrap.querySelector('[data-slot-feedback]');
            const choices = feedback && window.bookingChoices(providerSelect, roomSelect, timeSelect, feedback, {
                doctorBusy: wrap.dataset.doctorBusy, roomBusy: wrap.dataset.roomBusy,
                select: labels.selectTime, empty: labels.none,
            });
            if (choices) timeSelect.addEventListener('change', () => {
                delete wrap.dataset.prefillAppointmentTime;
                choices.sync();
            });

            function clearSlotError() {
                const existing = wrap.querySelector('.slot-load-error');
                if (existing) {
                    existing.remove();
                }
            }

            function showSlotError(msg) {
                clearSlotError();
                const errDiv = document.createElement('div');
                errDiv.className = 'slot-load-error text-red-500 text-xs mt-1.5 flex items-center gap-1';
                const icon = document.createElement('i');
                icon.className = 'fas fa-exclamation-circle';
                errDiv.appendChild(icon);
                errDiv.appendChild(document.createTextNode(msg));
                timeSelect?.parentNode?.appendChild(errDiv);
            }

            function normalizeDate(raw) {
                return window.parseClinicDateToIso ? (window.parseClinicDateToIso(raw) || raw) : raw;
            }

            let currentSlotRequestId = 0;
            let currentSlotAbort = null;

            function getClinicalProcedureId() {
                if (typeof wrap.closest !== 'function') return '';
                const val = String(wrap.closest('form')?.querySelector?.('input[name="clinical_procedure_id"]')?.value || '').trim();
                return /^[1-9]\d*$/.test(val) ? val : '';
            }

            function syncPastDateHint(isoDate) {
                if (!pastHintEl) return;
                const excludeId = String(wrap.dataset.excludeId || '').trim();
                const clinicToday = String(wrap.dataset.clinicToday || '').trim();
                const hintText = String(wrap.dataset.pastDateHint || '');
                const show = !excludeId && getClinicalProcedureId() === '' && clinicToday !== '' && /^\d{4}-\d{2}-\d{2}$/.test(isoDate) && isoDate < clinicToday && hintText !== '';
                pastHintEl.textContent = show ? hintText : '';
                pastHintEl.hidden = !show;
            }

            let previousDate = dateInput.value;
            function loadSlots(event) {
                const key = dateInput.value + '/' + durationSelect.value;
                if ((event?.target === providerSelect || event?.target === roomSelect) && choices?.reuse(key)) return;
                if (dateInput.value !== previousDate) {
                    delete wrap.dataset.prefillAppointmentTime;
                    previousDate = dateInput.value;
                } else if (choices && timeSelect.value) {
                    wrap.dataset.prefillAppointmentTime = timeSelect.value;
                }
                choices?.clear();
                const requestId = ++currentSlotRequestId;
                currentSlotAbort?.abort();
                currentSlotAbort = typeof AbortController === 'function' ? new AbortController() : null;
                const date = normalizeDate((dateInput?.value || '').trim());
                syncPastDateHint(date);
                const duration = durationSelect?.value || '';
                const providerUserId = providerSelect ? (providerSelect.value || '').trim() : '';
                clearSlotError();

                if (!date || !duration || durationSelect.validity?.valid === false || (!choices && (!providerUserId || !roomSelect?.value)) || roomSelect.disabled) {
                    setOptions(timeSelect, [{ value: '', label: labels.prerequisites }]);
                    applyPendingAppointmentTime(wrap, timeSelect);
                    return;
                }

                if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
                    setOptions(timeSelect, [{ value: '', label: labels.validDateFirst }]);
                    applyPendingAppointmentTime(wrap, timeSelect);
                    return;
                }

                setOptions(timeSelect, [{ value: '', label: labels.loading, disabled: true }], true);

                let targetUrl;
                try {
                    targetUrl = new URL(slotsUrl, window.location.origin);
                } catch (e) {
                    targetUrl = new URL(slotsUrl, window.location.href);
                }

                targetUrl.searchParams.set('date', date);
                targetUrl.searchParams.set('duration', duration);
                const excludeId = String(wrap.dataset.excludeId || '').trim();
                const editContext = String(wrap.dataset.editContext || '').trim();
                const procId = getClinicalProcedureId();
                if (wrap.dataset.intent === 'edit' || (/^[1-9]\d*$/.test(excludeId) && /^[a-f0-9]{64}$/.test(editContext))) {
                    targetUrl.searchParams.set('intent', 'edit');
                } else if (procId !== '') {
                    targetUrl.searchParams.set('intent', 'upcoming');
                    targetUrl.searchParams.set('clinical_procedure_id', procId);
                }
                if (/^[1-9]\d*$/.test(excludeId) && /^[a-f0-9]{64}$/.test(editContext)) {
                    targetUrl.searchParams.set('exclude_id', excludeId);
                    targetUrl.searchParams.set('edit_context', editContext);
                }

                if (choices) targetUrl.searchParams.set('partial', '1');
                else {
                    targetUrl.searchParams.set('provider_user_id', providerUserId);
                    targetUrl.searchParams.set('room_id', roomSelect.value);
                }

                const fetchOptions = {
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                };
                if (currentSlotAbort) {
                    fetchOptions.signal = currentSlotAbort.signal;
                }

                fetch(targetUrl.toString(), fetchOptions)
                    .then(async (response) => {
                        if (requestId !== currentSlotRequestId) {
                            return null;
                        }
                        let payload = null;
                        try {
                            payload = await response.json();
                        } catch (_) {
                            payload = null;
                        }
                        if (requestId !== currentSlotRequestId) {
                            return null;
                        }
                        if (payload === null || typeof payload !== 'object') {
                            throw new Error(labels.failed);
                        }
                        if (!response.ok) {
                            refreshCsrfFromPayload(payload);
                            const errMsg = (payload && typeof payload.error === 'string' && payload.error) ? payload.error : labels.failed;
                            const err = new Error(errMsg);
                            err.serverMessage = (payload && typeof payload.error === 'string' && payload.error) ? payload.error : '';
                            throw err;
                        }
                        return payload;
                    })
                    .then((payload) => {
                        if (requestId !== currentSlotRequestId) {
                            return;
                        }
                        if (payload && typeof payload.error === 'string' && payload.error !== '') {
                            refreshCsrfFromPayload(payload);
                            setOptions(timeSelect, [{ value: '', label: payload.error }], true);
                            showSlotError(payload.error);
                            return;
                        }
                        let rawSlots = normalizeSlotsPayload(payload);
                        if (choices) rawSlots = choices.filter(rawSlots, wrap.dataset.prefillAppointmentTime, key);
                        if (!rawSlots.length) {
                            setOptions(timeSelect, [{ value: '', label: labels.none }], false);
                            delete wrap.dataset.prefillAppointmentTime;
                            return;
                        }
                        setOptions(timeSelect, [{ value: '', label: labels.selectTime }].concat(rawSlots.map((slot) => {
                            const rawVal = slot.value || slot.time || slot;
                            const normVal = normalizeAppointmentTime(rawVal) || rawVal;
                            return {
                                value: normVal,
                                label: slot.display || slot.label || slot.time || normVal,
                            };
                        })), false);
                        applyPendingAppointmentTime(wrap, timeSelect);
                        delete wrap.dataset.prefillAppointmentTime;
                        choices?.sync();
                    })
                    .catch((error) => {
                        if (error?.name === 'AbortError' || requestId !== currentSlotRequestId) {
                            return;
                        }
                        const msg = error?.serverMessage || labels.failed;
                        setOptions(timeSelect, [{ value: '', label: msg }], true);
                        showSlotError(msg);
                    });
            }

            wrap.__loadAppointmentSlots = loadSlots;

            durationSelect?.addEventListener('input', loadSlots);
            // Select2 emits change too. Bind once so a selection does not cancel its own request.
            [dateInput, providerSelect, roomSelect].filter(Boolean).forEach((element) => {
                if (window.jQuery) {
                    window.jQuery(element).on('change', loadSlots);
                } else {
                    element.addEventListener('change', loadSlots);
                }
            });
            window.setTimeout(loadSlots, 120);
        });
    };

    window.initContextualTreatmentForms = function initContextualTreatmentForms(root) {
        const scope = root || document;
        scope.querySelectorAll('[data-contextual-treatment-form]').forEach((wrap) => {
            if (wrap.dataset.treatmentBound === '1') {
                if (typeof wrap.__syncTreatmentForm === 'function') {
                    wrap.__syncTreatmentForm();
                }
                return;
            }
            wrap.dataset.treatmentBound = '1';
            const form = wrap.closest('form');
            window.initTreatmentStock(form);
            const chargeToggle = wrap.querySelector('[data-charge-toggle]');
            const chargeBody = wrap.querySelector('[data-charge-body]');
            const providerType = wrap.querySelector('[data-charge-provider-type]');
            const providerUserWrap = wrap.querySelector('[data-provider-user-wrap]');
            const providerGuestWrap = wrap.querySelector('[data-provider-guest-wrap]');

            const syncChargeToggle = () => {
                if (!chargeToggle || !chargeBody) return;
                chargeBody.classList.toggle('hidden', !chargeToggle.checked);
            };

            const syncProviderFields = () => {
                const selected = providerType?.value || 'none';
                providerUserWrap?.classList.toggle('hidden', selected !== 'user');
                providerGuestWrap?.classList.toggle('hidden', selected !== 'guest');
                providerUserWrap?.querySelectorAll('select, input, textarea').forEach((field) => {
                    field.disabled = selected !== 'user';
                    if (selected !== 'user') {
                        field.value = '';
                        if (window.jQuery && field.tagName === 'SELECT') {
                            window.jQuery(field).val('').trigger('change');
                        }
                    }
                });
                providerGuestWrap?.querySelectorAll('select, input, textarea').forEach((field) => {
                    field.disabled = selected !== 'guest';
                    if (selected !== 'guest') field.value = '';
                });
            };

            chargeToggle?.addEventListener('change', syncChargeToggle);
            providerType?.addEventListener('change', syncProviderFields);
            if (window.jQuery && providerType) {
                window.jQuery(providerType).on('select2:select select2:clear change', syncProviderFields);
            }
            wrap.__syncTreatmentForm = function () {
                syncChargeToggle();
                syncProviderFields();
            };
            form.addEventListener('reset', () => queueMicrotask(wrap.__syncTreatmentForm));
            wrap.__syncTreatmentForm();
        });
    };

    window.initContextualExaminationForms = function initContextualExaminationForms(root) {
        const scope = root || document;
        scope.querySelectorAll('[data-contextual-exam]').forEach((wrap) => {
            if (wrap.dataset.examBound === '1') return;
            wrap.dataset.examBound = '1';
            const form = wrap.closest('form') || scope;
            const patientSelect = form.querySelector('[name="patient_id"]');

            const syncToggleVisual = (toggle) => {
                if (!toggle) return;
                const track = document.getElementById(toggle.dataset.trackId || '');
                const dot = document.getElementById(toggle.dataset.dotId || '');
                if (track) {
                    track.classList.toggle('bg-blue-500', toggle.checked);
                    track.classList.toggle('bg-gray-200', !toggle.checked);
                }
                if (typeof window.applyToggleDotState === 'function') {
                    window.applyToggleDotState(dot, toggle.checked);
                } else if (dot) {
                    dot.style.transform = toggle.checked
                        ? (document.documentElement.dir === 'rtl' ? 'translateX(-20px)' : 'translateX(20px)')
                        : 'translateX(0)';
                }
            };

            const syncHealthDetails = () => {
                const toggles = Array.from(wrap.querySelectorAll('.health-update-toggle')).filter((toggle) => !toggle.disabled);
                const anyChecked = toggles.some((toggle) => toggle.checked);
                const detailsId = toggles.find((toggle) => toggle.dataset.detailsId)?.dataset.detailsId;
                const detailsWrap = detailsId ? document.getElementById(detailsId) : wrap.querySelector('[id$="healthUpdateDetailsWrap"]');
                const detailsField = detailsWrap?.querySelector('textarea, input, select');
                if (detailsField) {
                    detailsField.disabled = !anyChecked;
                    if (!anyChecked) {
                        detailsField.value = '';
                    }
                }
            };

            wrap.querySelectorAll('[data-exam-optional-toggle]').forEach((toggle) => {
                const syncOptional = () => {
                    const section = document.getElementById(toggle.dataset.sectionId || '');
                    section?.classList.toggle('hidden', !toggle.checked);
                    syncToggleVisual(toggle);
                    if (!toggle.checked && section) {
                        section.querySelectorAll('input[type="checkbox"]').forEach((field) => {
                            field.checked = false;
                            syncToggleVisual(field);
                        });
                        section.querySelectorAll('textarea, input:not([type="hidden"]):not([type="checkbox"]), select').forEach((field) => {
                            field.value = '';
                            if (window.jQuery && field.tagName === 'SELECT') {
                                window.jQuery(field).trigger('change');
                            }
                        });
                    }
                    syncHealthDetails();
                };
                toggle.addEventListener('change', syncOptional);
                syncOptional();
            });

            wrap.querySelectorAll('.health-update-toggle').forEach((toggle) => {
                toggle.addEventListener('change', () => {
                    syncToggleVisual(toggle);
                    syncHealthDetails();
                });
                syncToggleVisual(toggle);
            });

            const syncPregnancy = () => {
                const selectedGender = (wrap.dataset.patientGender || patientSelect?.selectedOptions?.[0]?.dataset?.gender || '').toLowerCase();
                wrap.querySelectorAll('[data-pregnancy-only="1"]').forEach((item) => {
                    const shouldDisable = !!selectedGender && selectedGender !== 'female';
                    item.classList.toggle('hidden', shouldDisable);
                    item.querySelectorAll('input, select, textarea').forEach((field) => {
                        if (typeof field.dataset.pregnancyOriginalDisabled === 'undefined') {
                            field.dataset.pregnancyOriginalDisabled = field.disabled ? '1' : '0';
                        }
                        if (shouldDisable) {
                            if (field.type === 'checkbox' || field.type === 'radio') {
                                field.checked = false;
                            }
                            field.disabled = true;
                        } else {
                            field.disabled = field.dataset.pregnancyOriginalDisabled === '1';
                        }
                    });
                    item.querySelectorAll('.health-update-toggle').forEach(syncToggleVisual);
                });
                syncHealthDetails();
            };
            patientSelect?.addEventListener('change', syncPregnancy);
            syncPregnancy();
            syncHealthDetails();
        });
    };

    document.addEventListener('DOMContentLoaded', function () {
        window.initContextualAppointmentForms(document);
        window.initContextualTreatmentForms(document);
        window.initContextualExaminationForms(document);
    });
})();
