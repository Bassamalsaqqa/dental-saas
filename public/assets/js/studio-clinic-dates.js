(() => {
    'use strict';
    const {format, invalid, picker} = JSON.parse(document.getElementById('clinic-dates-config').textContent);
    const formatHint = format.replace('Y', 'YYYY').replace('m', 'MM').replace('d', 'DD');
    const dateError = `${invalid} \u2066${formatHint}\u2069`;
    const selector = 'input[data-clinic-date="1"]';
    const isRtl = document.documentElement.getAttribute('dir') === 'rtl';

    function formatClinicDateFromIso(iso) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(iso)) return iso || '';
        const [year, month, day] = iso.split('-');
        if (format === 'm/d/Y') return [month, day, year].join('/');
        if (format === 'd/m/Y') return [day, month, year].join('/');
        return iso;
    }

    function parseClinicDateToIso(raw) {
        if (!raw) return '';
        const value = raw.trim();
        let iso = value;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
            const parts = value.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
            if (!parts || !['m/d/Y','d/m/Y'].includes(format)) return null;
            const [, first, second, year] = parts;
            const [month, day] = format === 'm/d/Y' ? [first, second] : [second, first];
            iso = [year, month.padStart(2, '0'), day.padStart(2, '0')].join('-');
        }
        const [y, m, d] = iso.split('-').map(Number);
        const probe = new Date(Date.UTC(y, m - 1, d));
        return probe.getUTCFullYear() === y && probe.getUTCMonth() === m - 1 && probe.getUTCDate() === d ? iso : null;
    }

    function validateClinicDates(fields, normalize = false) {
        const values = new Map();
        for (const field of fields) {
            if (field.disabled || field.matches?.(':disabled')) continue;
            field.setCustomValidity('');
            const raw = field.value.trim();
            if (!raw && !field.required) continue;
            const iso = parseClinicDateToIso(raw);
            if (!iso) {
                field.setCustomValidity(dateError);
                field.reportValidity();
                return false;
            }
            values.set(field, iso);
        }
        if (normalize) values.forEach((iso, field) => { field.value = iso; });
        return true;
    }

    function initializeClinicDateInputs(root = document) {
        root.querySelectorAll(selector).forEach(field => {
            if (field.dataset.clinicDateInputBound) return;
            field.dataset.clinicDateInputBound = '1';
            const form = field.form;
            if (form && !form.dataset.clinicDateBound) {
                form.dataset.clinicDateBound = '1';
                form.addEventListener('submit', event => {
                    if (!event.defaultPrevented && !validateClinicDates(form.querySelectorAll(selector), true)) {
                        event.preventDefault();
                    }
                }, true);
            }
            const current = field.value.trim();
            const syncDateFieldChrome = () => {
                const nativePickerActive = field.type === 'date';
                if (nativePickerActive) {
                    if (isRtl) {
                        field.style.paddingLeft = '2.75rem';
                        field.style.paddingRight = '2.75rem';
                    } else {
                        field.style.paddingLeft = '1rem';
                        field.style.paddingRight = '2.75rem';
                    }
                } else {
                    field.style.removeProperty('padding-left');
                    field.style.removeProperty('padding-right');
                }
            };

            field.type = 'text';
            field.value = formatClinicDateFromIso(current);
            field.dir = 'ltr';
            field.setAttribute('placeholder', formatHint);
            field.setAttribute('autocomplete', 'off');
            field.inputMode = 'numeric';
            field.setAttribute('title', `${formatHint} ${picker}`);
            syncDateFieldChrome();

            const switchToPickerMode = () => {
                const raw = (field.value || '').trim();
                const iso = parseClinicDateToIso(raw);
                // A native date input would silently discard an incomplete typed value.
                if (raw && !iso) return;
                field.setCustomValidity('');
                field.type = 'date';
                field.value = iso || '';
                syncDateFieldChrome();
                if (typeof field.showPicker === 'function') {
                    try {
                        field.showPicker();
                    } catch (e) {
                        // no-op: browser may block showPicker unless user-initiated
                    }
                }
            };

            const switchToDisplayMode = () => {
                if (field.type === 'date') {
                    const iso = (field.value || '').trim();
                    field.type = 'text';
                    field.value = iso ? formatClinicDateFromIso(iso) : '';
                }
                field.setCustomValidity('');
                syncDateFieldChrome();
            };

            // Keep text mode by default so users can type dates manually with numpad.
            // Picker remains available via click, Alt+ArrowDown, or double-click.
            field.addEventListener('click', () => {
                if (field.type !== 'date') {
                    switchToPickerMode();
                }
            });
            field.addEventListener('keydown', (event) => {
                if (event.altKey && event.key === 'ArrowDown') {
                    event.preventDefault();
                    switchToPickerMode();
                }
            });
            field.addEventListener('dblclick', () => {
                if (field.type !== 'date') {
                    switchToPickerMode();
                }
            });
            for (const event of ['input', 'change']) {
                field.addEventListener(event, () => field.setCustomValidity(''));
            }
            field.addEventListener('invalid', () => field.setCustomValidity(dateError));
            field.form?.addEventListener('reset', () => field.setCustomValidity(''));
            field.addEventListener('blur', switchToDisplayMode);
        });

    }

    Object.assign(window, {formatClinicDateFromIso, parseClinicDateToIso, initializeClinicDateInputs, validateClinicDates});
    initializeClinicDateInputs();
})();
