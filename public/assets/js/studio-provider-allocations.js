/* Existing provider allocation presenter, with scoped idempotent mounting for native dialogs. The server remains authoritative. */
(()=>{'use strict';
window.initStudioProviderAllocations = (root = document) => root.querySelectorAll('[data-provider-rows], [data-context-split-rows]').forEach(section => {
    const form = section.closest('form');
    if (!form || section.dataset.providerBound) return;
    section.dataset.providerBound = 'true';
    const recovery = section.closest('[data-provider-recovery]');
    const pending = form.querySelector('[name="provider_recovery_pending"]');
    try {
        initialize(section, form, recovery, pending);
    } catch (error) {
        if (recovery) recovery.disabled = true;
        console.error('Provider initialization failed', error);
    }

});

function initialize(section, form, recovery, pending) {
    const splitToggle = section.querySelector('[name="provider_split_enabled"]');
    const splitFields = section.querySelector('[id$="providerSplitFields"]');
    const splitTrack = section.querySelector('[id$="providerSplitTrack"]');
    const splitDot = section.querySelector('[id$="providerSplitDot"]');
    const allocationsList = section.querySelector('[id$="providerAllocationsList"]');
    const addBtn = section.querySelector('[id$="addProviderAllocationBtn"]');
    const rowTemplate = section.querySelector('[data-provider-allocation-template]');
    const grossInput = form.querySelector('[data-finance-total], #totalAmountLive, [name="total_amount"], [name="amount"]');
    const drawer = section.dataset.contextSplitRows !== undefined;
    const defaultDate = section.dataset.contextSplitDate ?? section.dataset.providerDate;
    const initialRows = JSON.parse(section.dataset.contextSplitRows ?? section.dataset.providerRows);

    if (recovery || pending) {
        const keys = ['provider_type', 'provider_user_id', 'provider_name_snapshot', 'split_mode', 'split_value',
            'notes', 'provider_paid_amount', 'provider_paid_method', 'provider_paid_date'];
        if (!pending || !recovery || !splitToggle?.checked || !splitFields || !addBtn || !allocationsList
            || !Array.isArray(initialRows) || !initialRows.length || initialRows.length !== Number(recovery.dataset.providerRecovery)
            || !initialRows.every(row => row && typeof row.mark_paid_now === 'boolean' && typeof row.amountSubmitted === 'boolean'
                && keys.every(key => typeof row[key] === 'string')
                && ['user', 'guest'].includes(row.provider_type) && ['percent', 'fixed'].includes(row.split_mode))) {
            throw new Error('Invalid provider recovery');
        }
    }

    const initSelect2 = (select) => {
        if (!select || !window.jQuery || !window.jQuery.fn || !window.jQuery.fn.select2) {
            return;
        }
        const $select = window.jQuery(select);
        if ($select.data('select2')) {
            return;
        }
        const optionCount = select.options ? select.options.length : 0;
        const pageIsRtl = document.documentElement.getAttribute('dir') === 'rtl';
        const dropdownParent = typeof window.getAppSelect2DropdownParent === 'function'
            ? window.getAppSelect2DropdownParent(select)
            : (select.closest('.app-drawer__panel') ? window.jQuery(select.closest('.app-drawer__panel')) : window.jQuery(document.body));
        $select.select2({
            placeholder: select.dataset.placeholder || (pageIsRtl ? 'اختر خياراً...' : 'Select an option...'),
            dir: pageIsRtl ? 'rtl' : 'ltr',
            allowClear: false,
            width: '100%',
            theme: 'default',
            dropdownParent: dropdownParent,
            minimumResultsForSearch: optionCount > 5 ? 0 : Infinity,
            language: {
                noResults: function () {
                    return pageIsRtl ? 'لا توجد نتائج' : 'No results found';
                }
            }
        });
    };

    const syncToggleVisual = (row) => {
        const toggle = row.querySelector('.provider-paid-toggle');
        const chip = row.querySelector('.provider-pay-toggle');
        const track = row.querySelector('.provider-pay-toggle .toggle-track');
        const dot = row.querySelector('.provider-pay-toggle .toggle-dot');
        const active = !!toggle?.checked && !!splitToggle?.checked;

        chip?.classList.toggle('is-active', active);
        track?.classList.toggle('bg-blue-500', active);
        track?.classList.toggle('bg-gray-200', !active);

        if (dot) {
            window.applyToggleDotState?.(dot, active);
        }
    };

    const setVisible = (el, visible) => {
        if (!el) return;
        el.classList.toggle('hidden', !visible);
        el.style.display = visible ? '' : 'none';
    };

    const updateRowState = (row) => {
        const type = row.querySelector('.provider-type-select')?.value || 'user';
        setVisible(row.querySelector('.provider-user-wrap'), type === 'user');
        setVisible(row.querySelector('.provider-guest-wrap'), type === 'guest');
        const userSelect = row.querySelector('.provider-user-select');
        const guestInput = row.querySelector('.provider-guest-input');
        if (userSelect) {
            userSelect.required = splitToggle.checked && type === 'user';
            userSelect.disabled = type !== 'user';
            if (type !== 'user') {
                userSelect.value = '';
                if (drawer && window.jQuery) window.jQuery(userSelect).trigger('change.select2');
            }
        }
        if (guestInput) {
            guestInput.required = splitToggle.checked && type === 'guest';
            guestInput.disabled = type !== 'guest';
            if (type !== 'guest') {
                guestInput.value = '';
            }
        }

        const markPaidToggle = row.querySelector('.provider-paid-toggle');
        const markPaidInput = row.querySelector('.provider-mark-paid-input');
        const paidFields = row.querySelector('.provider-paid-fields');
        const active = !!markPaidToggle?.checked && !!splitToggle?.checked;
        if (markPaidInput) {
            markPaidInput.value = active ? '1' : '0';
        }
        row.querySelector('.provider-paid-method').required = active;
        if (drawer) {
            const date = row.querySelector('.provider-paid-date');
            date.disabled = !active;
            if (!active) date.setCustomValidity('');
        }
        setVisible(paidFields, active);
        syncToggleVisual(row);

        const splitValueInput = row.querySelector('.provider-split-value');
        if (splitValueInput) splitValueInput.required = splitToggle.checked;
    };

    const {updateSummary, bindAllocation} = window.bindFinanceProviderRows(
        section, grossInput, allocationsList, addBtn, updateRowState
    );

    const bindRow = (row, amountSubmitted) => {
        const providerTypeSelect = row.querySelector('.provider-type-select');
        const syncProviderType = () => {
            updateRowState(row);
            updateSummary();
        };
        const staff = row.querySelector('.provider-user-select');
        if (drawer && window.jQuery?.fn?.select2) window.jQuery(staff).on('change', updateSummary);
        else staff?.addEventListener('change', updateSummary);
        if (drawer && window.jQuery?.fn?.select2) {
            row.querySelectorAll('select[data-force-select2]').forEach(initSelect2);
            window.jQuery(providerTypeSelect).on('change', syncProviderType);
        } else {
            providerTypeSelect?.addEventListener('change', syncProviderType);
        }
        bindAllocation(row, amountSubmitted);
    };

    const addRow = (row = {}) => {
        const element = rowTemplate.content.firstElementChild.cloneNode(true);
        if (recovery && (!element.matches('.provider-allocation-row')
            || !element.querySelector('[name="provider_mark_paid_now[]"].provider-mark-paid-input') || [
            'provider-type-select', 'provider-user-select', 'provider-guest-input', 'provider-split-mode',
            'provider-split-value', 'provider-paid-toggle', 'provider-mark-paid-input', 'provider-remove-row',
            'provider-paid-amount', 'provider-paid-date', 'provider-paid-method',
        ].some(name => !element.querySelector('.' + name)))) throw new Error('Invalid provider template');
        if (row.historicalLabel) {
            const select = element.querySelector('.provider-user-select');
            const option = new Option(row.historicalLabel, String(row.provider_user_id));
            select.add(option);
            const discardHistory = () => {
                if (!option.selected || element.querySelector('.provider-type-select').value !== 'user') {
                    option.remove();
                }
            };
            select.addEventListener('change', discardHistory);
            element.querySelector('.provider-type-select').addEventListener('change', discardHistory);
        }
        const values = {
            provider_payout_id: row.id || '',
            provider_type: ['user', 'guest'].includes(row.provider_type) ? row.provider_type : 'user',
            provider_user_id: row.provider_user_id || '',
            provider_name_snapshot: row.provider_name_snapshot || '',
            provider_split_mode: ['percent', 'fixed'].includes(row.split_mode) ? row.split_mode : 'percent',
            provider_split_value: row.split_value ?? '',
            provider_split_notes: row.notes || '',
            provider_paid_amount: row.provider_paid_amount ?? '',
            provider_paid_method: row.provider_paid_method ?? 'cash',
            provider_paid_date: row.provider_paid_date ?? defaultDate,
        };
        Object.entries(values).forEach(([name, value]) => {
            const field = element.querySelector(`[name="${name}[]"]`);
            field.value = String(value);
            // A missing selection omits the column and invokes the server's absent-method default.
            if (name === 'provider_paid_method') {
                if (field.value !== String(value) || field.selectedIndex < 0) field.value = '';
                const option = field.selectedOptions[0];
                if (!option || option.disabled || (option.value && option.value !== String(value))) {
                    throw new Error('Invalid payment method binding');
                }
                option.defaultSelected = true;
            }
        });
        element.querySelector('.provider-paid-toggle').checked = !!row.mark_paid_now;
        allocationsList.appendChild(element);
        if (drawer) window.initializeClinicDateInputs?.(element);
        bindRow(element, row.amountSubmitted);
        updateSummary();
    };

    function syncSplitToggleState() {
        if (!splitToggle || !splitFields) return;
        if (splitToggle.checked) {
            splitFields.classList.remove('hidden');
            splitFields.style.display = '';
            splitTrack?.classList.remove('bg-gray-200');
            splitTrack?.classList.add('bg-blue-500');
            if (splitDot) window.applyToggleDotState?.(splitDot, true);
        } else {
            splitFields.classList.add('hidden');
            splitFields.style.display = 'none';
            splitTrack?.classList.remove('bg-blue-500');
            splitTrack?.classList.add('bg-gray-200');
            if (splitDot) window.applyToggleDotState?.(splitDot, false);
        }
        updateSummary();
    }

    initialRows.forEach((row) => addRow(row));
    addBtn?.addEventListener('click', () => addRow({ provider_type: 'user', split_mode: 'percent', split_value: '', provider_paid_method: 'cash', provider_paid_date: defaultDate }));
    splitToggle?.addEventListener('change', syncSplitToggleState);
    grossInput?.addEventListener('input', updateSummary);
    const recalcTriggers = [
        form.querySelector('[name="initial_receipt"]'),
        form.querySelector('[name="initial_payment_amount"]'),
        form.querySelector('[name="transaction_type"]'),
        form.querySelector('[name="amount_original"]'),
        form.querySelector('[name="exchange_rate"]'),
        form.querySelector('[name="currency"]'),
        form.querySelector('[name="discount_amount"]'),
        form.querySelector('[name="tax_percentage"]'),
        grossInput,
    ];
    recalcTriggers.forEach((el) => {
        if (!el) return;
        ['input', 'change', 'keyup', 'blur'].forEach((evt) => {
            el.addEventListener(evt, () => setTimeout(updateSummary, 0));
        });
    });
    form.addEventListener('finance:totalsUpdated', updateSummary);
    syncSplitToggleState();

    // A version without enabled rows means intentional removal. Only arm it after hydration.
    const versionGroup = section.querySelector('[data-provider-version]');
    if (versionGroup && initialRows.length && allocationsList.children.length === initialRows.length) {
        versionGroup.disabled = false;
    }
    const notice = form.querySelector('[data-provider-cleared]');
    if (recovery && ((!drawer && !notice) || allocationsList.children.length !== initialRows.length)) {
        throw new Error('Incomplete provider rows');
    }
    if (notice) {
        const patient = form.elements.namedItem('patient_id');
        const type = form.elements.namedItem('transaction_type');
        let expectedPatient = notice.dataset.recoveryPatient;
        let expectedType = notice.dataset.recoveryType;
        const changed = () => patient.value !== expectedPatient || type.value !== expectedType;
        const resetContext = () => {
            if (!changed()) return;
            splitToggle.checked = splitToggle.defaultChecked = false;
            allocationsList.replaceChildren();
            section.removeAttribute('data-provider-rows');
            addRow();
            syncSplitToggleState();
            expectedPatient = patient.value;
            expectedType = type.value;
            notice.hidden = false;
        };
        // Search temporarily clears the patient without a committed change.
        for (const field of [patient, type]) {
            field.addEventListener('change', resetContext);
        }
        form.addEventListener('submit', event => {
            if (!changed()) return;
            event.preventDefault();
            resetContext();
            notice.focus();
        }, true);
        resetContext();
    }
    if (recovery) {
        recovery.disabled = false;
        form.querySelector('[data-provider-retry]').hidden = true;
        pending.disabled = true;
    }
}
// Full pages defer finance-calc.js after this partial. Dialogs can mount later.
if (document.readyState === 'loading' || !window.bindFinanceProviderRows) {
    document.addEventListener('DOMContentLoaded', () => window.initStudioProviderAllocations());
} else {
    window.initStudioProviderAllocations();
}
})();
