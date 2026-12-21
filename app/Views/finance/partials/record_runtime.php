<script>
const financeBaseCurrency = '<?= esc($baseCurrency) ?>';
const financeFieldLabels = <?= json_encode([
    'invalidDate' => lang('Finance.invalidSettlementDate'),
    'datePicker' => lang('Finance.datePickerHint'),
    'invalidRate' => lang('Finance.invalidDocumentRate'),
    'invalidAmount' => lang('Finance.twoDecimalAmount'),
    'excess' => lang('Finance.invalidPaymentAmount'),
    'refundExcess' => lang('Finance.invalidRefundAmount'),
    'conversion' => lang('Finance.invalidConversion'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function openFinanceModal(id, trigger = null) { window.StudioFinanceTask?.open(id, trigger); }
function closeFinanceModal(id) { window.StudioFinanceTask?.requestClose(id); }

document.querySelectorAll('.finance-inline-modal-form input[data-clinic-date="1"]').forEach(field => {
    field.required = true;
});

function syncSettlementForm(form) {
    if (!form) {
        return;
    }

    const currencyInput = form.querySelector('[data-settlement-currency]');
    const rateInput = form.querySelector('[data-settlement-rate]');
    const amountInput = form.querySelector('input[name="amount_original"], input[name="amount"]');
    const baseOutput = form.querySelector('[data-settlement-base]');
    if (!amountInput || !baseOutput) {
        return;
    }

    const currency = currencyInput ? currencyInput.value : financeBaseCurrency;
    if (rateInput) {
        // A repeated input/change or a rejected submission must preserve the current draft.
        if (rateInput.dataset.currency !== undefined && rateInput.dataset.currency !== currency) {
            rateInput.value = '';
            rateInput.setCustomValidity('');
        }
        rateInput.dataset.currency = currency;
        rateInput.readOnly = currency === financeBaseCurrency;
        rateInput.required = !rateInput.readOnly;
        if (rateInput.readOnly) rateInput.value = '1.00';
    }

    const fx = form.querySelector('[data-settlement-fx]');
    if (fx) fx.hidden = currency === financeBaseCurrency;
    baseOutput.value = window.financeReceiptPreview(amountInput.value, rateInput?.value ?? '1');
    const limit = form.dataset.verifiedLimit;
    const remaining = window.financeRemainderPreview(limit, baseOutput.value);
    const invalidConversion = amountInput.value && (rateInput?.value ?? '1') && !baseOutput.value;
    const excess = form.id === 'invoiceRefundForm' ? financeFieldLabels.refundExcess : financeFieldLabels.excess;
    amountInput.setCustomValidity(invalidConversion ? financeFieldLabels.conversion : limit && baseOutput.value && !remaining ? excess : '');

    const preview = form.querySelector('[data-receipt-preview]');
    if (!preview) return;
    preview.hidden = !remaining;
    preview.querySelector('bdi').textContent = remaining ? remaining + ' ' + financeBaseCurrency : '';
}

function initSettlementForm(form) {
    if (!form) {
        return;
    }

    // Number controls discard Arabic digits on paste before an input listener can normalize them.
    for (const field of form.querySelectorAll('[data-receipt-amount], [data-settlement-rate]')) {
        if (field.inputMode !== 'decimal') continue;
        field.type = 'text';
        field.pattern = String.raw`(?!0*(?:\.0{1,2})?$)(?:[0-9]{1,15}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})`;
        field.addEventListener('input', () => {
            const normalized = (window.StudioDigits?.(field.value) ?? field.value).replace(/٫/g, '.');
            if (normalized !== field.value) {
                const caret = field.selectionStart;
                field.value = normalized;
                field.setSelectionRange(caret, caret);
            }
            field.setCustomValidity('');
        });
        if (field.hasAttribute('data-receipt-amount')) {
            field.addEventListener('invalid', () => {
                if (field.validity.valueMissing || field.validity.patternMismatch) field.setCustomValidity(financeFieldLabels.invalidAmount);
            });
        }
    }
    const rate = form.querySelector('[data-settlement-rate]');
    if (rate) {
        rate.addEventListener('invalid', () => rate.setCustomValidity(financeFieldLabels.invalidRate));
        rate.addEventListener('input', () => rate.setCustomValidity(''));
        rate.addEventListener('change', () => rate.setCustomValidity(''));
        form.addEventListener('reset', () => rate.setCustomValidity(''));
    }
    const method = form.querySelector('select[name="payment_method"]');
    const receivingAccount = form.querySelector('[data-receiving-account-label]');
    if (method && receivingAccount) {
        const showAccount = () => {
            const label = method.selectedOptions[0]?.dataset.receivingAccount || '';
            receivingAccount.textContent = label;
            receivingAccount.parentElement.hidden = !label;
        };
        method.addEventListener('change', showAccount);
        showAccount();
    }

    const watchedInputs = form.querySelectorAll('input[name="amount_original"], input[name="amount"], [data-settlement-currency], [data-settlement-rate]');
    watchedInputs.forEach((input) => {
        input.addEventListener('input', function () { syncSettlementForm(form); });
        input.addEventListener('change', function () { syncSettlementForm(form); });
    });

    syncSettlementForm(form);
}

async function markAsPaid(transactionId) {
    let context;try {context=await window.StudioSettlement.forUrl(`<?= base_url('finance') ?>/${transactionId}/mark-paid`);}catch{window.StudioDialogs?.notice(window.StudioSettlement?.labels.settlementConflictHelp);return;}
    if (window.StudioDialogs && await window.StudioDialogs.confirm(<?= json_encode(lang('Finance.confirmMarkTransactionPaid'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,{title:<?= json_encode(lang('Finance.markAsPaid'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,confirmLabel:<?= json_encode(lang('Finance.markAsPaid'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,subject:<?= json_encode((string)($finance['invoice_number']??$finance['id']),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>})) {
        const csrfHeader = window.csrfConfig?.header || 'X-CSRF-TOKEN';
        const csrfToken = window.getCsrfToken ? window.getCsrfToken() : '';
        fetch(`<?= base_url('finance') ?>/${transactionId}/mark-paid`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                [csrfHeader]: csrfToken
            },
            body:JSON.stringify(window.StudioSettlement.fields({},context))
        })
        .then(response => response.json())
        .then(data => {
            if (data.csrf_token) {
                window.refreshCsrfToken(data.csrf_token);
            }
            if (data.success) {
                location.reload();
            } else {
                window.StudioDialogs.notice('<?= lang('Finance.errorPrefix') ?>: ' + data.message);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            window.StudioDialogs.notice('<?= lang('Finance.errorUpdatingTransaction') ?>');
        });
    }
}

async function deleteFinance(id) {
    if (window.StudioDialogs && await window.StudioDialogs.confirm(<?= json_encode(lang('Finance.confirmDeleteTransaction'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,{title:<?= json_encode(lang('Studio.delete'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,confirmLabel:<?= json_encode(lang('Studio.delete'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,subject:<?= json_encode((string)($finance['invoice_number']??$finance['id']),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,destructive:true})) {
        const csrfHeader = window.csrfConfig?.header || 'X-CSRF-TOKEN';
        const csrfToken = window.getCsrfToken ? window.getCsrfToken() : '';
        fetch(`<?= base_url('finance') ?>/${id}`, {
            method: 'DELETE',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                [csrfHeader]: csrfToken
            }
        })
        .then(response => response.json())
        .then(data => {
            if (data.csrf_token) {
                window.refreshCsrfToken(data.csrf_token);
            }
            if (data.success) {
                window.location.href = '<?= base_url('finance') ?>';
            } else {
                window.StudioDialogs.notice('<?= lang('Finance.errorPrefix') ?>: ' + data.message);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            window.StudioDialogs.notice('<?= lang('Finance.errorDeletingTransaction') ?>');
        });
    }
}

async function closeBalance(transactionId) {
    if (!window.StudioDialogs) return;
    let context;try{context=await window.StudioSettlement.forUrl(`<?= base_url('finance') ?>/${transactionId}/close-balance`);}catch{window.StudioDialogs.notice(window.StudioSettlement?.labels.settlementConflictHelp);return;}
    const reason = await window.StudioDialogs.reason(<?= json_encode(lang('Finance.confirmCloseBalance'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,<?= json_encode(lang('Finance.reasonOptionalPrompt'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,{title:<?= json_encode(lang('Finance.closeBalanceCredit'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,confirmLabel:<?= json_encode(lang('Finance.closeBalanceCredit'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,subject:<?= json_encode((string)($finance['invoice_number']??$finance['id']),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,destructive:true});
    if (reason === null) return;
    const formData = new FormData();
    formData.append('reason', reason);
    window.StudioSettlement.fields(formData,context);

    const csrfHeader = window.csrfConfig?.header || 'X-CSRF-TOKEN';
    const csrfToken = window.getCsrfToken ? window.getCsrfToken() : '';

    fetch(`<?= base_url('finance') ?>/${transactionId}/close-balance`, {
        method: 'POST',
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            [csrfHeader]: csrfToken
        },
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.csrf_token) {
            window.refreshCsrfToken(data.csrf_token);
        }
        if (data.success) {
            location.reload();
        } else {
            window.StudioDialogs.notice('<?= lang('Finance.errorPrefix') ?>: ' + data.message);
        }
    })
    .catch(error => {
        console.error('Error:', error);
        window.StudioDialogs.notice('<?= lang('Finance.errorClosingBalance') ?>');
    });
}

for (const [id, suffix] of [['invoicePaymentForm','payments'],['invoiceRefundForm','payments/refund']]) {
    const form = document.getElementById(id);
    if (!form) continue;
    form.dataset.settlementUrl = <?= json_encode(base_url('finance/'.(int)$finance['id'].'/'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?> + suffix;
    initSettlementForm(form);
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        event.preventDefault();
        syncSettlementForm(form);
        if (!form.reportValidity()) return;
        window.StudioFinanceTask?.submit(form, <?= json_encode(base_url('finance/'.(int)$finance['id'].'/'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?> + suffix);
    });
}

let voidLocked = false;
async function voidPayment(paymentId) {
    const task = window.StudioFinanceTask;
    const panel = document.getElementById('void-task');
    if (voidLocked || !task || !panel || !window.StudioDialogs) return;
    voidLocked = true;
    const trigger = document.activeElement;
    let cancelled = false;
    const controls = [...document.querySelectorAll('[data-finance-void-payment], [data-finance-open="paymentModal"], [data-finance-open="refundModal"]')]
        .filter(button => !button.disabled);
    controls.forEach(button => button.disabled = true);
    const box = panel.querySelector('.finance-task-feedback');
    const url = `<?= base_url('finance') ?>/<?= (int)$finance['id'] ?>/payments/${paymentId}/void`;
    let submitted = false;
    try {
        const context = await window.StudioSettlement.forUrl(url);
        if (context.booking_conflict) {
            window.StudioDialogs.notice(<?= json_encode(lang('Finance.bookingConflict')) ?>);
            return;
        }
        const receipt = context.reversible?.[paymentId];
        if (!receipt) {
            window.StudioDialogs.notice(<?= json_encode(lang('Finance.nothingToReverse')) ?>);
            return;
        }
        const isolate = value => '\u2066' + value + '\u2069';
        const date = receipt.date ? (window.formatClinicDateFromIso?.(receipt.date) || receipt.date) : <?= json_encode(lang('Finance.unknown')) ?>;
        const reason = await window.StudioDialogs.reason(
            <?= json_encode(lang('Finance.reverseRemainder')) ?>,
            <?= json_encode(lang('Finance.voidReasonPrompt')) ?>, {
                title: <?= json_encode(lang('Finance.voidPayment')) ?>,
                confirmLabel: <?= json_encode(lang('Finance.voidPayment')) ?>,
                subject: [isolate(context.transaction_id), <?= json_encode(lang('Finance.receiptLabel')) ?> + ' ' + isolate('#' + paymentId),
                    isolate(date), isolate(receipt.amount + ' ' + context.currency)].join(' · '),
                destructive: true
            });
        if (reason === null) {
            cancelled = true;
            return;
        }
        const formData = new FormData();
        formData.append('notes', reason);
        window.StudioSettlement.fields(formData,context);

        const token = window.getCsrfToken?.() || '';
        task.feedback(panel, 'financePending');
        box.scrollIntoView({block:'nearest'});
        submitted = true;
        const {response, result} = await task.post(url, formData, token);
        if (result === null) {
            task.feedback(panel, 'financeDenied', true);
            return;
        }
        if (response.status >= 500) throw Error('Unconfirmed reversal');
        if (result.csrf_token) window.refreshCsrfToken?.(result.csrf_token);
        if (response.ok && result.success === true) {
            location.reload();
        } else if (result.success === false && typeof result.message === 'string' && result.message) {
            task.feedback(panel, 'financeRequestFailed', true);
            box.querySelector('p').textContent = result.message;
        } else {
            throw Error('Unconfirmed reversal');
        }
    } catch {
        if (submitted) task.feedback(panel, 'financeUnconfirmed', true);
        else window.StudioDialogs.notice(window.StudioSettlement?.labels.settlementConflictHelp);
    } finally {
        if (!submitted) {
            box.hidden = true;
            controls.forEach(button => button.disabled = false);
            voidLocked = false;
            if (cancelled && trigger?.dataset.financeVoidPayment === String(paymentId)) {
                // Let Studio finish its own dialog focus restoration first.
                requestAnimationFrame(() => {
                    const active = document.activeElement;
                    if (trigger.isConnected && !trigger.disabled
                        && (active === document.body || active?.closest("#studio-action-dialog:not([open])"))) {
                        trigger.focus();
                    }
                });
            }
        }
    }
}

// A fragment-only navigation can expose stale receipts on a second review.
document.querySelector('#void-task a')?.addEventListener('click', event => {
    if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    history.replaceState(history.state, '', event.currentTarget.href);
    location.reload();
});

function syncExpenseSettlementLiquidityField() {
    const settlementMethod = document.querySelector('#invoicePaymentForm select[name="payment_method"]');
    const settlementField = document.getElementById('settlementLiquidityAccountField');
    const settlementInput = document.getElementById('settlementLiquidityAccount');
    if (!settlementField || !settlementMethod) {
        return;
    }

    settlementField.classList.remove('hidden');
    if (settlementInput) {
        settlementInput.disabled = false;
        if (!settlementInput.value) {
            const defaultAccount = settlementMethod.value === 'cash' ? 'safe_cash' : 'bank';
            settlementInput.value = defaultAccount;
        }
    }
}

document.querySelector('#invoicePaymentForm select[name="payment_method"]')?.addEventListener('change', syncExpenseSettlementLiquidityField);
syncExpenseSettlementLiquidityField();

document.querySelectorAll('.provider-payout-payment-form').forEach((form) => {
    const methodInput = form.querySelector('.provider-payout-method-input');
    const liquidityField = form.querySelector('.provider-payout-liquidity-account-field');
    const liquidityInput = form.querySelector('select[name="liquidity_account"]');
    const modalToClose = form.dataset.financeModalClose;

    const syncProviderPayoutLiquidityField = () => {
        if (!methodInput || !liquidityField) {
            return;
        }
        const isCheck = methodInput.value === 'check';
        liquidityField.classList.toggle('hidden', !isCheck);
        if (liquidityInput) {
            liquidityInput.disabled = !isCheck;
            if (!isCheck) {
                liquidityInput.value = 'bank';
            }
        }
    };

    methodInput?.addEventListener('change', syncProviderPayoutLiquidityField);
    syncProviderPayoutLiquidityField();

    form.addEventListener('submit', function (event) {
        if (event.defaultPrevented) return;
        event.preventDefault();
        window.StudioFinanceTask?.submit(form, form.dataset.url, data => {
            if (methodInput?.value !== 'check') data.delete('liquidity_account');
        });
    });
});
</script>
