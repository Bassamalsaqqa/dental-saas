window.loadReceiptHandoff = (reminder, paymentDrawer = null) => {
    let handoff, stopFallback, loading = false, failures = 0;
    const labels = JSON.parse(reminder.dataset.receiptHandoff);
    const status = reminder.querySelector('[data-invoice-status]');
    const retry = reminder.querySelector('[data-invoice-retry]');
    const open = () => !paymentDrawer || paymentDrawer.getAttribute('aria-hidden') === 'false';
    const form = reminder.closest('form');
    const type = form.elements.transaction_type;
    const separate = reminder.querySelector('[data-invoice-separate]');
    if (form.elements.after_payment && separate) {
        const preview = form.elements.payment_preview;
        const syncPreview = () => { preview.disabled = type.value !== 'payment'; };
        syncPreview();
        type.addEventListener('change', syncPreview);
        const fallback = () => {
            separate.disabled = reminder.querySelector('[data-invoice-fallback]').hidden = preview.disabled;
            if (separate.disabled) separate.checked = false;
        };
        fallback();
        type.addEventListener('change', fallback);
        form.addEventListener('submit', event => {
            if (!handoff && type.value === 'payment' && !separate.checked) {
                event.preventDefault();
                separate.focus();
            }
        }, true);
        stopFallback = () => type.removeEventListener('change', fallback);
    }
    const sync = async () => {
        if (!open()) return handoff?.close();
        if (handoff) return handoff.open();
        if (loading) return;
        loading = true;
        status.textContent = labels.loading;
        if (document.activeElement === retry) status.focus();
        retry.hidden = true;
        try {
            // A failed module fetch can be cached for the lifetime of the page.
            const url = new URL(reminder.dataset.module, document.baseURI);
            if (failures) url.searchParams.set('retry', failures);
            await import(url.href);
            if (!open()) return;
            handoff = window.initReceiptHandoff(form, reminder);
            stopFallback?.();
            retry.removeEventListener('click', sync);
        } catch {
            failures++;
            status.textContent = labels.loadFailed;
            retry.hidden = false;
        } finally {
            loading = false;
        }
    };
    retry.addEventListener('click', sync);
    if (paymentDrawer) new MutationObserver(sync).observe(paymentDrawer, { attributes:true, attributeFilter:['aria-hidden'] });
    sync();
};

(() => {
  // Fresh web inputs must already fit the displayed scale.
  const scaled = (value, places) => {
    if (!/^(?:\d{1,15}(?:\.\d*)?|\.\d+)$/.test(String(value))) return null;
    const [whole, fraction = ''] = String(value).split('.');
    if (fraction.length > places || String(value).endsWith('.')) return null;
    const digits = fraction.padEnd(places, '0');
    return BigInt(whole + digits);
  };
  const money = cents => (Number(cents) / 100).toFixed(2);

  const convert = (amount, rate, receipt = false) => {
    const cents = scaled(amount, 2);
    const hundredths = scaled(rate, 2);
    if (!cents || !hundredths || cents > (receipt ? 999999999999999n : 999999999999n)
        || hundredths > (receipt ? 99999999999n : 99999999n)) return '';
    const converted = (cents * hundredths + 50n) / 100n;
    return converted && converted <= (receipt ? 99999999999999n : 9999999999n) ? money(converted) : '';
  };
  window.financeReceiptPreview = (amount, rate) => convert(amount, rate, true);

  // Preview only. Use the refreshed invoice due and the converted booked amount, in cents.
  window.financeRemainderPreview = (due, booked) => {
    const balance = scaled(due, 2);
    const received = scaled(booked, 2);
    if (!balance || !received || received > balance) return '';
    const left = balance - received;
    return String(left / 100n) + '.' + String(left % 100n).padStart(2, '0');
  };

  // Finance::normalizeProviderSplitPayloads rounds each share before adding it.
  const providerShareCents = (gross, mode, value) => {
    const raw = parseFloat(value);
    if (!Number.isFinite(raw) || raw <= 0) return 0n;
    if (mode === 'fixed') {
      if (raw >= Number(gross) / 100) return gross;
      // Keep the previous preview for off-step input without rewriting the field.
      return scaled(value, 2) ?? scaled(raw.toFixed(2), 2);
    }
    if (raw >= 100) return gross;
    // Retain the percentage's precision until the share is rounded.
    const [coefficient, exponent = '0'] = String(raw).split('e');
    const places = coefficient.split('.')[1]?.length || 0;
    const divisor = 100n * 10n ** BigInt(places - Number(exponent));
    return (gross * scaled(coefficient, places) + divisor / 2n) / divisor;
  };

  window.bindFinanceProviderRows = (section, grossInput, allocationsList, addBtn, updateRowState) => {
    const grossPreview = section.querySelector('[id$="splitGrossPreview"]');
    const providerPreview = section.querySelector('[id$="splitProviderPreview"]');
    const clinicPreview = section.querySelector('[id$="splitClinicPreview"]');
    const grossCents = () => scaled(grossInput?.value, 2) ?? 0n;
    const share = (gross, row) => {
      const mode = row.querySelector('.provider-split-mode').value;
      const basis = row.querySelector('[name^="provider_earning_basis"]');
      if (basis) {
        const staff = row.querySelector('.provider-type-select').value === 'user';
        const doctor = row.querySelector('.provider-user-select');
        const label = row.querySelector('[data-collected]');
        const fields = basis.form.elements;
        const selected = staff && mode === 'percent' && fields.transaction_type?.value === 'invoice'
          ? [...basis.form.querySelectorAll('[data-clinical-charge-line]:checked:enabled')] : [];
        const current = doctor.selectedOptions[0]?.dataset.basis;
        const frozen = selected[0]?.dataset.completionBasis;
        const verified = selected.length && ['collected','completed'].includes(frozen) &&
          selected.every(box => box.dataset.completedProvider === doctor.value && box.dataset.completionBasis === frozen);
        const review = staff && doctor.value && mode === 'percent' && (selected.length ? !verified : current !== 'collected');
        basis.value = review ? '' : verified ? frozen : 'collected';
        label.textContent = review ? label.dataset.review : mode === 'percent' ? ' · ' + label.dataset[basis.value] : '';
        row.querySelector('.provider-split-value').setCustomValidity(review && fields.provider_split_enabled.checked ? label.dataset.review : '');
        if (review) return 0n;
        if (mode === 'percent' && basis.value === 'collected' && basis.form.elements.transaction_type?.value === 'invoice') {
          const paid = fields.initial_receipt?.checked ? scaled(fields.initial_payment_amount?.value, 2) ?? 0n : 0n;
          const rate = scaled(fields.exchange_rate?.value || '1', 6) ?? 0n;
          const collected = fields.initial_receipt?.checked ? (paid * rate + 500000n) / 1000000n
            : scaled(basis.form.dataset.appliedCredit, 2) ?? 0n;
          if (collected < gross) gross = collected;
        }
      }
      return providerShareCents(gross, mode, row.querySelector('.provider-split-value').value);
    };

    const updateSummary = () => {
      const gross = grossCents();
      let total = 0n;
      const rows = allocationsList.querySelectorAll('.provider-allocation-row');
      const totals = grossPreview?.closest?.('dl');
      totals?.classList.toggle('hidden', rows.length < 2);
      rows.forEach((row, index) => {
        const cents = share(gross, row);
        total += cents;
        row.querySelector('.provider-row-share-value').textContent = money(cents);
        updateRowState(row);
        // Disabled guest/staff controls leave holes in individual columns.
        row.querySelectorAll('[name^="provider_"]').forEach(field => {
          field.name = field.name.replace(/\[\d*\]$/, '[' + index + ']');
        });
        const remove = row.querySelector('.provider-remove-row');
        remove.disabled = rows.length <= 1;
        remove.classList.toggle('hidden', remove.disabled);
      });
      if (total > gross) total = gross;
      if (grossPreview) grossPreview.textContent = money(gross);
      if (providerPreview) providerPreview.textContent = money(total);
      if (clinicPreview) clinicPreview.textContent = money(gross - total);
    };

    const bindAllocation = (row, amountSubmitted) => {
      row.querySelector('.provider-split-mode').addEventListener('change', updateSummary);
      row.querySelector('.provider-split-value').addEventListener('input', updateSummary);
      const pay = row.querySelector('.provider-paid-toggle');
      const amount = row.querySelector('.provider-paid-amount');
      let untouched = !amountSubmitted && !pay.checked && !amount.value;
      amount.addEventListener('input', () => { untouched = false; });
      pay.addEventListener('change', () => {
        if (pay.checked && untouched && !amount.value) amount.value = money(share(grossCents(), row));
        untouched = false;
        updateRowState(row);
      });
      row.querySelector('.provider-remove-row').addEventListener('click', () => {
        if (allocationsList.children.length <= 1) return;
        const adjacent = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        updateSummary();
        const input = adjacent?.querySelector('.provider-split-value:enabled');
        (input || addBtn)?.focus();
      });
    };
    return {updateSummary, bindAllocation};
  };

  const bindPatientLink = (form) => {
    const patient = form.querySelector('[data-studio-patient-picker]');
    if (!patient) return;
    const statement = form.querySelector('[data-patient-statement]');
    const fullPage = form.closest('[data-native-create-dialog]')?.querySelector('[data-native-fullpage]');
    if (!statement && !fullPage) return;
    const sync = () => {
      if (!form.isConnected) return;
      const selected = !patient.disabled && /^[1-9]\d*$/.test(patient.value);
      for (const [link, key] of [[statement, 'account'], [fullPage, 'patient_id']]) {
        if (!link) continue;
        const url = new URL(link.href);
        if (link === statement) {
          url.searchParams.delete('account');
          url.searchParams.set('task', 'receive');
        }
        if (selected) url.searchParams.set(key, patient.value);
        else url.searchParams.delete(key);
        link.href = url.href;
      }
    };
    patient.addEventListener('change', sync);
    patient.addEventListener('patientselection', sync);
    // A replacement search clears the select silently. Escape restores it and stops bubbling.
    form.addEventListener('input', event => {
      if (event.target.id === patient.id + '-search') sync();
    });
    form.addEventListener('keydown', event => {
      if (event.key === 'Escape' && event.target.id === patient.id + '-search') setTimeout(sync, 0);
    }, true);
    form.addEventListener('reset', () => setTimeout(sync, 0));
    sync();
  };

  // Number fields can discard Arabic digits before input fires. A drawer can open
  // before the deferred Studio script or its lazy invoice lookup has loaded.
  const decimalInput = (field, requirePositive = false) => {
    if (!field || (field.type !== 'number' && !field.name?.startsWith('line_prices['))) return;
    field.type = 'text';
    field.dir = 'ltr';
    field.inputMode = 'decimal';
    const positive = !requirePositive ? '' : String.raw`(?!0*(?:\.0{1,2})?$)`;
    field.pattern = positive + String.raw`(?:[0-9]+(?:\.[0-9]{1,2})?|\.[0-9]{1,2})`;
    field.addEventListener('input', () => {
      const latin = window.StudioDigits?.(field.value) ?? field.value.replace(/[٠-٩۰-۹]/gu, d => String(d.charCodeAt(0) & 15));
      const normalized = latin.replace(/٫/g, '.');
      if (normalized === field.value) return;
      const caret = field.selectionStart;
      field.value = normalized;
      field.setSelectionRange(caret, caret);
    }, true);
  };
  window.initReceiptMoneyInputs = form => {
    decimalInput(form.elements.amount_original);
    decimalInput(form.elements.exchange_rate, true);
  };

  const bindCheckoutCredit = (form, offer, cash, total, currency, base, refresh) => {
    const patient = form.elements.patient_id;
    const toggle = offer.querySelector('[data-use-credit]');
    const label = toggle.closest('label');
    const panel = offer.querySelector('fieldset');
    const rows = panel.querySelector('[data-credit-rows]');
    const status = offer.querySelector('[role="status"]');
    const retry = offer.querySelector('button');
    const confirm = panel.querySelector('[type="checkbox"]');
    const [used, due] = panel.querySelectorAll('output bdi');
    let draft = JSON.parse(offer.dataset.draft);
    const reviewedTotal = panel.querySelector('[name="initial_credit[total]"]');
    const reviewedUse = panel.querySelector('[name="initial_credit[used]"]');
    let active = '', inputs = [], edited = false, generation = 0;
    const preview = () => {
      panel.hidden = panel.disabled = !toggle.checked;
      for (const {input, name} of inputs) input.name = toggle.checked ? name : '';
      if (!toggle.checked) {
        confirm.checked = false;
        form.dataset.appliedCredit = '';
        return;
      }
      const balance = scaled(total.value, 2) || 0n;
      let left = balance, invalid = false;
      for (const {input, free} of inputs) {
        if (!edited) {
          const amount = left < free ? left : free;
          input.value = amount ? money(amount) : '';
        }
        const amount = scaled(input.value || '0', 2);
        const error = amount === null || amount > free || (amount > 0n && amount > left) || (input.value !== '' && !amount);
        invalid ||= error;
        input.setCustomValidity(error ? offer.dataset.error : '');
        left -= amount || 0n;
      }
      const valid = !invalid && left >= 0n && left < balance;
      const applied = valid ? money(balance - left) : '';
      if (reviewedTotal.value !== total.value) confirm.checked = false;
      reviewedTotal.value = total.value;
      reviewedUse.value = applied;
      confirm.setCustomValidity(valid ? '' : offer.dataset.error);
      used.textContent = valid ? applied + ' ' + base : '—';
      due.textContent = valid ? money(left) + ' ' + base : '—';
      form.dataset.appliedCredit = applied;
    };
    const sync = async () => {
      const eligible = form.elements.transaction_type.value === 'invoice' && currency.value === base;
      const id = eligible && !patient.disabled && /^[1-9]\d*$/.test(patient.value) ? patient.value : '';
      // Searching temporarily clears the picker. Escape restores the same selection.
      if (eligible && !id && active) {
        offer.hidden = panel.disabled = true;
        form.dataset.appliedCredit = '';
        return;
      }
      if (id === active) {
        if (id && (!label.hidden || !retry.hidden || status.textContent)) offer.hidden = false;
        return preview();
      }
      if (active) draft = {};
      const request = ++generation;
      const reset = toggle.checked;
      active = id;
      toggle.checked = false;
      offer.hidden = !id;
      retry.hidden = label.hidden = true;
      inputs = [];
      rows.replaceChildren();
      preview();
      if (reset) refresh();
      if (!id) return;
      status.textContent = offer.dataset.loading;
      try {
        const response = await fetch(offer.dataset.creditOffer + '/' + id, {cache:'no-store', redirect:'error'});
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (request !== generation) return;
        status.textContent = '';
        if (data.unit !== base || !data.rows.length) {
          offer.hidden = true;
          return;
        }
        // Never restore just the surviving part of a rejected distribution.
        const revisions = new Map(data.rows.map(row => [String(row.id), row.revision]));
        if (Object.entries(draft).some(([key, row]) => revisions.get(key) !== row.revision)) draft = {};
        let available = 0n;
        edited = false;
        for (const row of data.rows) {
          const free = BigInt(row.free);
          available += free;
          const field = document.createElement('label');
          field.className = 'form-field';
          const caption = document.createElement('bdi');
          caption.textContent = [row.number, row.date, money(free) + ' ' + base].join(' · ');
          const name = 'initial_credit[rows][' + row.id + ']';
          const input = document.createElement('input');
          input.type = 'number';
          decimalInput(input, true);
          if (Object.hasOwn(draft, row.id)) {
            input.value = draft[row.id].amount;
            edited = true;
          }
          const revision = document.createElement('input');
          revision.type = 'hidden';
          revision.name = name + '[revision]';
          revision.value = row.revision;
          field.append(caption, input, revision);
          rows.append(field);
          inputs.push({input, free, name:name + '[amount]'});
        }
        draft = {};
        panel.querySelector('[data-credit-limit]').hidden = !data.limited;
        label.querySelector('bdi').textContent = money(available) + ' ' + base;
        label.hidden = false;
        toggle.checked = edited && !cash.checked;
        if (toggle.checked) refresh();
      } catch {
        if (request !== generation) return;
        status.textContent = offer.dataset.failed;
        retry.hidden = false;
      }
    };
    retry.addEventListener('click', () => { active = ''; sync(); });
    toggle.addEventListener('change', () => {
      if (toggle.checked && cash.checked) {
        cash.checked = false;
        cash.dispatchEvent(new Event('change'));
      } else refresh();
    });
    cash.addEventListener('change', () => { if (cash.checked) toggle.checked = false; });
    rows.addEventListener('input', () => {
      edited = true;
      confirm.checked = false;
      form.dispatchEvent(new CustomEvent('finance:totalsUpdated'));
    });
    patient.addEventListener('change', () => {
      // The picker emits change for Clear and patientselection during a temporary search.
      if (!patient.value) {
        generation++;
        active = '';
        draft = {};
        inputs = [];
        edited = toggle.checked = confirm.checked = false;
        offer.hidden = label.hidden = retry.hidden = true;
        status.textContent = label.querySelector('bdi').textContent = '';
        rows.replaceChildren();
        preview();
      }
      refresh();
    });
    patient.addEventListener('patientselection', refresh);
    form.addEventListener('finance:totalsUpdated', sync, true);
  };

  const initForm = (target) => {
    const form = target?.matches?.('form') ? target : target?.closest?.('form');
    if (!form || form.dataset.financeCalcBound === '1') return;
    form.dataset.financeCalcBound = '1';
    bindPatientLink(form);
    if (form.id === 'patientPaymentDrawerForm') window.initReceiptMoneyInputs(form);

    const field = (selector) => form.querySelector(selector);
    const amountInput = field('#amountOriginal, [name="amount_original"]');
    const rateInput = field('#exchangeRate, [name="exchange_rate"]');
    const currencySelect = field('#currencySelect, [name="currency"]');
    const convertedOutput = field('[data-finance-converted], #amountConverted');
    const discountInput = field('#discountAmount, [name="discount_amount"]');
    const discountMode = field('[name="discount_mode"]');
    const discountError = field('[data-discount-error]');
    if (discountMode) decimalInput(discountInput);
    const taxInput = field('#taxPercentage, [name="tax_percentage"]');
    const totalOutput = field('[data-finance-total], #totalAmountLive');
    const methodSelect = field('#paymentMethod, [name="payment_method"]');
    const checkField = field('[data-check-scan-field], #checkScanField');
    const checkInput = field('#checkScanInput, [name="check_scan"]');
    const checkName = field('[data-check-scan-name], #checkScanName');
    const transactionTypeSelect = field('[name="transaction_type"]');
    const serviceTypeSelect = field('[name="service_type"]');
    const serviceDetailsField = field('[name="service_details"]');
    const chargePicker = field('[data-clinical-charge-picker]');
    const chargeTotal = field('[data-clinical-charge-total]');
    const chargeCheckboxes = Array.from(form.querySelectorAll('[data-clinical-charge-line]'));
    const prices = new Map();
    for (const editor of form.querySelectorAll('[data-line-editor]')) {
      const price = editor.querySelector('input[required]');
      decimalInput(price);
      prices.set(editor.dataset.lineEditor, {editor, price});
    }
    const optionalToggle = field('[data-finance-optional-toggle]');
    const optionalSections = Array.from(form.querySelectorAll('[data-finance-optional]'));
    const optionalChevron = field('[data-finance-optional-chevron]');
    const paidDateField = field('[data-finance-paid-date-field]');
    const dueDateField = field('[data-finance-due-date-field]');
    const expenseStatusSelect = field('[data-expense-payment-status]');

    form.addEventListener('invalid', event => {
      const panel = event.target.closest('details.finance-entry-details');
      if (panel) panel.open = true;
    }, true);
    const receiptSection = field('[data-initial-receipt-section]');
    const receiptCheckbox = field('[data-initial-receipt]');
    const receiptAmount = field('[data-initial-payment-amount]');
    const creditOffer = field('[data-credit-offer]');

    const remaining = field('[data-checkout-balance]');
    const baseCurrency = form.getAttribute('data-base-currency') || 'ILS';
    if (remaining && receiptAmount) {
      decimalInput(receiptAmount, true);
      const unit = field('[data-receipt-unit]');
      const preview = () => {
        unit.textContent = currencySelect.value;
        const received = window.financeReceiptPreview(receiptAmount.value, currencySelect.value === baseCurrency ? '1' : rateInput?.value);
        const left = window.financeRemainderPreview(totalOutput.value, received);
        const error = !receiptAmount.disabled && receiptAmount.value && totalOutput.value && !left ? remaining.dataset.error : '';
        receiptAmount.setCustomValidity(error);
        remaining.textContent = error || (left ? remaining.dataset.label + ' · \u2066' + left + ' ' + baseCurrency + '\u2069' : '');
      };
      receiptAmount.addEventListener('input', preview);
      form.addEventListener('finance:totalsUpdated', preview);
    }

    const historical = form.hasAttribute('data-historical-expense');
    const booking = form.dataset;
    const rates = new Map();
    if (booking.bookedCurrency) rates.set(booking.bookedCurrency, booking.bookedRate);
    let activeCurrency = currencySelect?.value || baseCurrency;
    const updateTotal = () => {
      if (!totalOutput || historical) return;
      const foreign = currencySelect?.value !== baseCurrency;
      const sameCurrency = booking.bookedCurrency && currencySelect?.value === booking.bookedCurrency;
      const sameRate = booking.bookedRate === '' ? rateInput?.value === ''
        : Number(rateInput?.value) === Number(booking.bookedRate);
      const unchanged = sameCurrency && sameRate && amountInput.value !== '' &&
        Number(amountInput.value) === Number(booking.bookedOriginal) &&
        Number(discountInput?.value || 0) === Number(booking.bookedDiscount) &&
        Number(taxInput?.value || 0) === Number(booking.bookedTax);
      if (rateInput) rateInput.required = foreign && !(unchanged && booking.bookedRate === '');
      if (unchanged) {
        convertedOutput.value = booking.bookedAmount;
        totalOutput.value = booking.bookedTotal;
        form.dispatchEvent(new CustomEvent('finance:totalsUpdated'));
        return;
      }
      const amount = scaled(convertedOutput?.value, 2);
      let discount = scaled(discountInput?.value || '0', 2);
      if (discountMode && discountInput) {
        const duplicate = discount > 0n && selectedChargeLines().some(line => line.dataset.discounted === '1');
        const invalid = discount === null || (discountMode.value === 'percent' && discount > 10000n);
        const message = duplicate ? discountMode.dataset.lineDiscount : invalid ? discountMode.dataset.invalid : '';
        discountInput.setCustomValidity(message);
        if (discountError) {
          discountError.textContent = message;
          discountError.hidden = !message;
        }
        if (duplicate) discount = null;
        if (discountMode.value === 'percent') {
          discount = discount !== null && discount <= 10000n && amount !== null
            ? (amount * discount + 5000n) / 10000n : null;
        }
      }
      const percent = scaled(taxInput?.value || '0', 2);
      let preview = '';
      if (amount !== null && discount !== null && discount <= amount && percent !== null
          && Number(taxInput?.value || 0) <= 100) {
        const taxable = amount - discount;
        const total = taxable + (taxable * percent + 5000n) / 10000n;
        if (total <= 9999999999n) preview = money(total);
      }
      totalOutput.value = preview;
      form.dispatchEvent(new CustomEvent('finance:totalsUpdated'));
    };

    let invalidSelection = false;
    const updateConverted = () => {
      if (invalidSelection) {
        if (convertedOutput) convertedOutput.value = '';
        if (totalOutput) totalOutput.value = '';
        form.dispatchEvent(new CustomEvent('finance:totalsUpdated'));
        return;
      }
      if (historical) return;
      const currency = currencySelect?.value || baseCurrency;
      if (convertedOutput) {
        convertedOutput.value = amountInput?.value === '' && !amountInput.validity?.badInput
          ? '0.00' : convert(amountInput?.value, currency === baseCurrency ? '1' : rateInput?.value);
      }
      updateTotal();
    };

    const toggleCheck = () => {
      const isCheck = (methodSelect?.value || '').toLowerCase() === 'check';
      if (checkField) {
        checkField.style.display = isCheck ? 'block' : 'none';
      }
      if (!isCheck) {
        if (checkInput) {
          checkInput.value = '';
        }
        if (checkName) {
          checkName.textContent = '';
        }
      }
    };

    // Keep the select successful in FormData. Only its alternatives are locked.
    const currencyOptions = Array.from(currencySelect?.options || []).filter(option => !option.disabled);
    let chargeCurrency = null;
    const toggleCurrencyFields = () => {
      if (currencySelect && chargeCurrency) currencySelect.value = chargeCurrency;
      const currency = currencySelect?.value || baseCurrency;
      const requiresRate = currency !== baseCurrency;
      const rateField = field('[data-exchange-rate-field], #exchangeRateField');
      const convertedField = field('[data-finance-converted-field]');
      if (rateField) {
        rateField.style.display = requiresRate ? 'block' : 'none';
      }
      if (convertedField) {
        convertedField.style.display = requiresRate ? 'block' : 'none';
      }
      if (rateInput && !historical) {
        if (activeCurrency !== currency) {
          rates.set(activeCurrency, rateInput.value);
          rateInput.value = rates.get(currency) ?? '';
          activeCurrency = currency;
        }
        rateInput.required = requiresRate;
        if (!requiresRate) {
          // A former foreign currency may now be the clinic default.
          rateInput.value = booking.bookedCurrency === currency ? booking.bookedRate : '1.00';
        }
      }
    };

    const bindLive = (el, fn) => {
      if (!el) return;
      el.addEventListener('input', fn);
      el.addEventListener('change', fn);
      el.addEventListener('keyup', fn);
      el.addEventListener('blur', fn);
    };

    const toggleTransactionDates = () => {
      const transactionType = transactionTypeSelect?.value || form.querySelector('[name="transaction_type"][type="hidden"]')?.value || '';
      const expenseStatus = expenseStatusSelect?.value || '';
      const showPaidDate = expenseStatus
        ? ['paid', 'partial'].includes(expenseStatus)
        : ['payment', 'refund', 'adjustment'].includes(transactionType) || (transactionType === 'invoice' && receiptCheckbox?.checked);
      const showDueDate = expenseStatus
        ? ['pending', 'partial'].includes(expenseStatus)
        : transactionType === 'invoice';
      const setFieldState = (container, visible) => {
        if (!container) return;
        container.classList.toggle('hidden', !visible);
        container.querySelectorAll('input, select, textarea').forEach((input) => {
          input.disabled = !visible;
        });
      };
      setFieldState(paidDateField, showPaidDate);
      setFieldState(dueDateField, showDueDate);
    };

    const setOptionalDetails = (expanded) => {
      optionalSections.forEach((section) => section.classList.toggle('hidden', !expanded));
      optionalToggle?.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      optionalChevron?.classList.toggle('rotate-180', expanded);
    };

    const selectedChargeLines = () => chargeCheckboxes.filter((checkbox) => !checkbox.disabled && checkbox.checked);

    let pickerLockedAmount = false;
    const chargeLabels = selected => selected.map(box => box.dataset.label || '').filter(Boolean).join('\n');
    let pickerDetails = chargeLabels(selectedChargeLines());
    let discountDrafts = {};
    let invoiceMode = discountMode?.value;
    let previousMode;
    const syncDiscount = () => {
      if (!discountMode || !discountInput) return;
      const invoice = transactionTypeSelect?.value === 'invoice';
      if (invoice && previousMode === 'other') discountMode.value = invoiceMode;
      discountMode.disabled = discountMode.hidden = !invoice;
      if (invoice) invoiceMode = discountMode.value;
      else discountMode.value = 'amount';
      const mode = invoice ? invoiceMode : 'other';
      if (previousMode && previousMode !== mode) {
        discountDrafts[previousMode] = discountInput.value;
        discountInput.value = discountDrafts[mode] || '';
      }
      previousMode = mode;
    };
    discountMode?.addEventListener('change', () => { syncDiscount(); updateConverted(); });
    const syncClinicalChargePicker = () => {
      syncDiscount();
      const transactionType = transactionTypeSelect?.value || form.querySelector('[name="transaction_type"][type="hidden"]')?.value || '';
      const isInvoice = transactionType === 'invoice';
      const collecting = isInvoice && receiptCheckbox?.checked;
      const usingCredit = isInvoice && creditOffer?.querySelector('[data-use-credit]').checked;
      const invoiceHelp = field('[data-invoice-only]');
      if (invoiceHelp) invoiceHelp.hidden = !isInvoice || collecting || usingCredit;
      const label = field('[data-method-label]');
      if (label) label.textContent = isInvoice && !collecting ? label.dataset.expected : label.dataset.method;
      const detail = field('[data-receipt-detail]');
      if (detail) detail.hidden = !collecting;
      const submit = field('[data-invoice-label]') || (transactionTypeSelect && form.closest('#finance-create-dialog')?.querySelector('[data-native-submit]'));
      if (submit) {
        submit.dataset.defaultLabel ??= submit.textContent;
        submit.textContent = collecting ? submit.dataset.checkoutLabel : usingCredit ? creditOffer.dataset.submit : isInvoice ? submit.dataset.invoiceLabel
          : transactionType === 'payment' ? submit.dataset.paymentLabel : submit.dataset.defaultLabel;
      }
      const paymentHelp = field('[data-payment-only]');
      if (paymentHelp) paymentHelp.hidden = transactionType !== 'payment';
      if (chargePicker) {
        chargePicker.classList.toggle('hidden', !isInvoice);
      }
      chargeCheckboxes.forEach((checkbox) => {
        checkbox.disabled = !isInvoice || checkbox.hasAttribute('data-unsupported-unit');
        const fields = prices.get(checkbox.value);
        if (fields) {
          const hide = checkbox.disabled || !checkbox.checked;
          fields.editor.hidden = hide;
          fields.price.setCustomValidity('');
          for (const input of fields.editor.querySelectorAll('input')) input.disabled = hide;
        }
        checkbox.setCustomValidity('');
      });

      if (receiptSection) {
        receiptSection.hidden = !isInvoice;
        if (!isInvoice && receiptCheckbox) receiptCheckbox.checked = false;
        if (receiptCheckbox) receiptCheckbox.disabled = !isInvoice;
        if (receiptAmount) {
          receiptAmount.disabled = !isInvoice || !receiptCheckbox?.checked;
          receiptAmount.required = isInvoice && !!receiptCheckbox?.checked;
        }
      }

      const selected = selectedChargeLines();
      const currencies = new Set(selected.map(checkbox => checkbox.dataset.currency));
      const unit = selected[0]?.dataset.currency;
      chargeCurrency = currencies.size === 1 && unit && currencyOptions.some(option => option.value === unit) ? unit : null;
      let sum = 0n;
      let invalidPrice;
      for (const box of selected) {
        const price = prices.get(box.value)?.price;
        const amount = scaled(price?.value ?? box.dataset.amount, 2);
        if (amount === null) invalidPrice ??= price;
        else sum += amount;
      }
      if (sum <= 0n || sum > 999999999999n) {
        invalidPrice ??= prices.get(selected[0]?.value)?.price;
        chargeCurrency = null;
      }
      if (invalidPrice) {
        invalidPrice.setCustomValidity(chargePicker.dataset.priceError);
        chargeCurrency = null;
      }
      if (selected.length && chargePicker && chargePicker.dataset.reselect !== '1') {
        chargePicker.dataset.reselect = '1';
        const source = field('[name="source_modal"]');
        // Interrupted retries authenticate the original source. The picker still
        // enforces selection and posts the checked lines for server revalidation.
        const pending = field('[name="provider_recovery_pending"]');
        if ((!pending || pending.disabled) && source && !source.value.endsWith('_reselect')) {
          source.value += '_reselect';
        }
      }
      const needsSelection = isInvoice && chargePicker?.dataset.reselect === '1' && !selected.length;
      invalidSelection = needsSelection || (selected.length > 0 && !chargeCurrency);
      if (invalidSelection && selected.length && !invalidPrice) selected[0].setCustomValidity(chargePicker.dataset.currencyError);
      if (chargePicker?.dataset.reselect === '1') {
        amountInput.setCustomValidity(needsSelection ? chargePicker.dataset.currencyError : '');
        amountInput.required = !needsSelection;
        const warning = field('[data-charge-warning]');
        if (warning) warning.hidden = !needsSelection;
        if (needsSelection) amountInput.value = '';
      }
      const total = chargeCurrency ? money(sum) : '';
      currencyOptions.forEach(option => {
        option.disabled = chargeCurrency !== null && option.value !== chargeCurrency;
      });
      if (chargeTotal) {
        chargeTotal.textContent = needsSelection || invalidPrice ? '' : invalidSelection ? chargePicker.dataset.currencyError
          : chargeCurrency ? chargeCurrency + ' ' + total : '0.00';
      }

      if (selected.length > 0) {
        if (amountInput && (!amountInput.readOnly || pickerLockedAmount)) {
          pickerLockedAmount = true;
          amountInput.value = total;
          amountInput.readOnly = true;
        }
        if (currencySelect && chargeCurrency) {
          currencySelect.value = chargeCurrency;
          currencySelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (serviceTypeSelect) {
          serviceTypeSelect.value = 'treatment';
          if (window.jQuery) {
            window.jQuery(serviceTypeSelect).val('treatment').trigger('change');
          }
        }
        if (serviceDetailsField && !serviceDetailsField.readOnly && (!serviceDetailsField.value || serviceDetailsField.value === pickerDetails)) {
          pickerDetails = chargeLabels(selected);
          serviceDetailsField.value = pickerDetails;
        }
      } else {
        if (pickerLockedAmount) {
          amountInput.readOnly = false;
          amountInput.value = '';
          pickerLockedAmount = false;
        }
        if (pickerDetails && serviceDetailsField?.value === pickerDetails) serviceDetailsField.value = '';
        pickerDetails = null;
      }

      updateConverted();
    };

    bindLive(amountInput, updateConverted);
    bindLive(rateInput, updateConverted);
    bindLive(discountInput, updateConverted);
    bindLive(taxInput, updateConverted);


    currencySelect?.addEventListener('change', () => {
      toggleCurrencyFields();
      updateConverted();
    });

    if (creditOffer) bindCheckoutCredit(form, creditOffer, receiptCheckbox, totalOutput, currencySelect, baseCurrency, syncClinicalChargePicker);
    receiptCheckbox?.addEventListener('change', () => {
      syncClinicalChargePicker();
      toggleTransactionDates();
    });
    methodSelect?.addEventListener('change', toggleCheck);
    transactionTypeSelect?.addEventListener('change', () => {
      syncClinicalChargePicker();
      toggleTransactionDates();
    });
    expenseStatusSelect?.addEventListener('change', toggleTransactionDates);
    chargeCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', syncClinicalChargePicker));
    for (const {price} of prices.values()) price.addEventListener('input', syncClinicalChargePicker);

    if (window.jQuery) {
      if (currencySelect) {
        window.jQuery(currencySelect).on('select2:select select2:clear change', () => {
          toggleCurrencyFields();
          updateConverted();
        });
      }
      if (methodSelect) {
        window.jQuery(methodSelect).on('select2:select select2:clear change', toggleCheck);
      }
      if (transactionTypeSelect) {
        window.jQuery(transactionTypeSelect).on('select2:select select2:clear change', () => {
          syncClinicalChargePicker();
          toggleTransactionDates();
        });
      }
      if (expenseStatusSelect) {
        window.jQuery(expenseStatusSelect).on('select2:select select2:clear change', toggleTransactionDates);
      }
    }

    optionalToggle?.addEventListener('click', () => {
      setOptionalDetails(optionalToggle.getAttribute('aria-expanded') !== 'true');
    });

    checkInput?.addEventListener('change', () => {
      if (checkName) {
        checkName.textContent = checkInput.files?.[0]?.name || '';
      }
    });

    const recomputeAll = () => {
      toggleCurrencyFields();
      syncClinicalChargePicker();
      toggleTransactionDates();
      updateConverted();
      toggleCheck();
      if (optionalToggle) {
        setOptionalDetails(optionalToggle.getAttribute('aria-expanded') === 'true');
      }
    };

    if (discountMode) form.addEventListener('reset', event => setTimeout(() => {
      if (event.defaultPrevented) return;
      discountDrafts = {};
      previousMode = undefined;
      invoiceMode = discountMode.value;
      recomputeAll();
    }, 0));

    const notifyInitialValuesReady = () => {
      form.dispatchEvent(new Event('studio:initial-values-ready', { bubbles: true }));
    };

    recomputeAll();
    notifyInitialValuesReady();
    setTimeout(() => {
      recomputeAll();
      notifyInitialValuesReady();
    }, 0);
  };

  const init = (root) => {
    const scope = root || document;
    scope.querySelectorAll('[data-finance-calc]').forEach(initForm);
  };

  window.initFinanceCalculators = init;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => init(document));
  } else {
    init(document);
  }
})();
