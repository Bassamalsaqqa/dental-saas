<script>
const financeBaseCurrency = '<?= esc($baseCurrency) ?>';
const financeFieldLabels = <?= json_encode([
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

document.querySelectorAll('#currency-review [data-review-reference]').forEach(button => {
    button.hidden = false;
    button.addEventListener('click', async () => {
        const section = button.closest('#currency-review');
        const feedback = section.querySelector('[data-reference-feedback]');
        try {
            await navigator.clipboard.writeText(button.dataset.reviewReference);
            feedback.textContent = button.dataset.copied;
        } catch {
            const selection = window.getSelection();
            selection.selectAllChildren(section.querySelector('strong bdi'));
            feedback.textContent = button.dataset.fallback;
        }
    });
});

function reversedDue(due, credit, amount) {
    // The invoice reopens only after any existing patient credit has been used.
    if (![due, credit, amount].every(value => /^\d+\.\d{2}$/.test(value))) return '';
    const cents = value => BigInt(value.replace('.', ''));
    const balance = cents(due) + cents(amount) - cents(credit);
    if (balance <= 0n) return '0.00';
    return String(balance / 100n) + '.' + String(balance % 100n).padStart(2, '0');
}

function paymentReference(id) {
    return <?= json_encode(lang('Finance.paymentRecordReference')) ?> + ' \u2066#' + id + '\u2069';
}

function refreshRefundReceipts(form, receipt, context) {
    const entries = Object.entries(context.reversible ?? {});
    const validFacts = [context.facts.due, context.facts.patient_credit].every(value => /^\d+\.\d{2}$/.test(value));
    if (!validFacts) throw Error('Invalid refund preview');
    form.dataset.refundDue = context.facts.due;
    form.dataset.patientCredit = context.facts.patient_credit;
    const preselect = form.dataset.preselectReceipt || '';
    const expectedInput = form.querySelector('[data-expected-receipt-id]');
    if (expectedInput) expectedInput.value = preselect;
    const staleNotice = form.querySelector('[data-targeted-receipt-stale]');
    if (staleNotice) staleNotice.hidden = true;
    const details = form.querySelector('#refundReceiptDetails');
    details.hidden = true;
    details.textContent = '';
    receipt.replaceChildren();
    if (preselect) {
        const match = entries.find(([id]) => String(id) === preselect);
        if (!match) {
            receipt.add(new Option(<?= json_encode(lang('ReceiptLink.selectedReceiptStale')) ?>, '', true, true));
            form.querySelector('button[type="submit"]').disabled = true;
            if (staleNotice) staleNotice.hidden = false;
            return;
        }
        const [id, entry] = match;
        const date = entry.date && (window.formatClinicDateFromIso?.(entry.date) || entry.date);
        const option = new Option(date || <?= json_encode(lang('Finance.unknown')) ?>, id, true, true);
        details.textContent = [entry.method, entry.amount + ' ' + context.currency, paymentReference(id)].filter(Boolean).join(' · ');
        details.hidden = false;
        option.dataset.limit = entry.amount;
        receipt.add(option);
        receipt.value = id;
        form.querySelector('button[type="submit"]').disabled = false;
        return;
    }
    if (entries.length !== 1) {
        receipt.add(new Option(entries.length ? <?= json_encode(lang('Finance.selectRefundReceipt')) ?>
            : <?= json_encode(lang('Finance.nothingToReverse')) ?>, '', true, true));
    }
    const labels = entries.map(([, entry]) => {
        const date = entry.date && (window.formatClinicDateFromIso?.(entry.date) || entry.date);
        return [date, entry.method, entry.amount + ' ' + context.currency].filter(Boolean)
            .map(value => '\u2068' + value + '\u2069').join(' · ');
    });
    const counts = new Map();
    for (const label of labels) counts.set(label, (counts.get(label) || 0) + 1);
    for (const [index, [id, entry]] of entries.entries()) {
        const label = labels[index];
        const text = counts.get(label) > 1 ? label + ' · \u2066#' + id + '\u2069' : label;
        const option = new Option(text, id, entries.length === 1, entries.length === 1);
        option.dataset.limit = entry.amount;
        receipt.add(option);
    }
    form.querySelector('button[type="submit"]').disabled = !entries.length;
    if (entries.length !== 1 && (!form.contains(document.activeElement)
        || document.activeElement.matches('[data-finance-close]'))) receipt.focus();
}

function syncSettlementForm(form, context) {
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
    if (form.dataset.suggestDue && context?.facts && currency === financeBaseCurrency
        && (!amountInput.value || amountInput.value === amountInput.dataset.suggested)
        && context.currency === currency && context.facts.due === form.dataset.verifiedLimit
        && /^\d+\.\d{2}$/.test(context.facts.due)) {
        amountInput.value = context.facts.due === '0.00' ? '' : context.facts.due;
        amountInput.dataset.suggested = context.facts.due;
    }
    if (amountInput.dataset.suggested && currency !== financeBaseCurrency) {
        if (amountInput.value === amountInput.dataset.suggested) amountInput.value = '';
        delete amountInput.dataset.suggested;
    }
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
    const receipt = form.querySelector('[name="related_payment_id"]');
    if (receipt && context) refreshRefundReceipts(form, receipt, context);
    const limit = receipt?.selectedOptions[0]?.dataset.limit || form.dataset.verifiedLimit;
    const remaining = window.financeRemainderPreview(limit, baseOutput.value);
    const invalidConversion = amountInput.value && (rateInput?.value ?? '1') && !baseOutput.value;
    const excess = form.id === 'invoiceRefundForm' ? financeFieldLabels.refundExcess : financeFieldLabels.excess;
    amountInput.setCustomValidity(invalidConversion ? financeFieldLabels.conversion : limit && baseOutput.value && !remaining ? excess : '');

    const preview = form.querySelector('[data-receipt-preview]');
    if (!preview) return;
    if (receipt) {
        const due = remaining && receipt.value ? reversedDue(form.dataset.refundDue, form.dataset.patientCredit, baseOutput.value) : '';
        preview.hidden = !form.dataset.verifiedLimit;
        preview.querySelector('[data-refund-due]').textContent = due ? due + ' ' + financeBaseCurrency : '—';
        return;
    }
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
        form.addEventListener('reset', () => {
            // Native reset restores the original currency and rate together before select changes fire.
            delete rate.dataset.currency;
            rate.setCustomValidity('');
        });
    }
    const method = form.querySelector('select[name="payment_method"]');
    const refundAccount = form.querySelector('#refundAccount');
    if (method && refundAccount) {
        const syncAccounts = () => {
            const allowed = (method.selectedOptions[0]?.dataset.accounts || '').split(' ').filter(Boolean);
            for (const option of refundAccount.options) {
                option.hidden = option.disabled = !!option.value && !allowed.includes(option.value);
            }
            refundAccount.value = allowed.length === 1 ? allowed[0] : '';
        };
        method.addEventListener('change', syncAccounts);
        syncAccounts();
    }
    form.querySelector('[name="related_payment_id"]')?.addEventListener('change', () => syncSettlementForm(form));
    const receivingAccount = form.querySelector('[data-receiving-account-label]');
    if (receivingAccount) {
        const showAccount = () => {
            const label = form.querySelector('input[name="payment_method"]:checked')?.dataset.receivingAccount || '';
            receivingAccount.textContent = label;
            receivingAccount.parentElement.hidden = !label;
        };
        form.addEventListener('change', showAccount);
        form.addEventListener('reset', () => queueMicrotask(showAccount));
        showAccount();
    }

    const watchedInputs = form.querySelectorAll('input[name="amount_original"], input[name="amount"], [data-settlement-currency], [data-settlement-rate]');
    watchedInputs.forEach((input) => {
        input.addEventListener('input', function () { delete input.dataset.suggested; syncSettlementForm(form); });
        input.addEventListener('change', function () { syncSettlementForm(form); });
    });

    syncSettlementForm(form);
}

async function markAsPaid(transactionId) {
    let context;try {context=await window.StudioSettlement.forUrl(`<?= base_url('finance') ?>/${transactionId}/mark-paid`);}catch{window.StudioDialogs?.notice(window.StudioSettlement?.labels.settlementConflictHelp);return;}
    if (window.StudioDialogs && await window.StudioDialogs.confirm(<?= json_encode(lang('Finance.confirmMarkTransactionPaid'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,{title:<?= json_encode(lang('Finance.markAsPaid'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,confirmLabel:<?= json_encode(lang('Finance.markAsPaid'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,subject:<?= json_encode((string)($finance['invoice_number']??$finance['transaction_id']??lang('Finance.unknown')),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>})) {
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
    if (window.StudioDialogs && await window.StudioDialogs.confirm(<?= json_encode(lang('Finance.confirmDeleteTransaction'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,{title:<?= json_encode(lang('Studio.delete'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,confirmLabel:<?= json_encode(lang('Studio.delete'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,subject:<?= json_encode((string)($finance['invoice_number']??$finance['transaction_id']??lang('Finance.unknown')),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,destructive:true})) {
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

for (const [id, suffix] of [['invoicePaymentForm','payments'],['invoiceRefundForm','payments/refund']]) {
    const form = document.getElementById(id);
    if (!form) continue;
    form.dataset.settlementUrl = <?= json_encode(base_url('finance/'.(int)$finance['id'].'/'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?> + suffix;
    initSettlementForm(form);
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        event.preventDefault();
        syncSettlementForm(form);
        if (!form.reportValidity()) {
            window.StudioFinanceTask?.displayDates?.(form);
            return;
        }
        window.StudioFinanceTask?.submit(form, <?= json_encode(base_url('finance/'.(int)$finance['id'].'/'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?> + suffix);
    });
}

const correctionPatient = <?= json_encode(array_values(array_filter([$relatedPartyValue ?? '', $patient['patient_id'] ?? '', $finance['invoice_number'] ?? ''])), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

let correctionLocked = false;
document.querySelector('[data-finance-close-balance]')?.addEventListener('click', () => correctInvoice(null));
function voidPayment(paymentId) {
    return correctInvoice(paymentId);
}
async function correctInvoice(paymentId) {
    const waiver = paymentId === null;
    const task = window.StudioFinanceTask;
    const panel = document.getElementById('void-task');
    if (correctionLocked || !task || !panel || !window.StudioDialogs) return;
    correctionLocked = true;
    const trigger = document.activeElement;
    let cancelled = false;
    const controls = [...document.querySelectorAll('[data-finance-close-balance], [data-finance-void-payment], [data-finance-open="paymentModal"], [data-finance-open="refundModal"]')]
        .filter(button => !button.disabled);
    controls.forEach(button => button.disabled = true);
    const box = panel.querySelector('.finance-task-feedback');
    const invoiceId = <?= (int) $finance['id'] ?>;
    const invoice = `<?= base_url('finance') ?>/${invoiceId}`;
    const url = waiver ? invoice + '/close-balance' : invoice + `/payments/${paymentId}/void`;
    let submitted = false;
    try {
        const context = await window.StudioSettlement.forUrl(url);
        if (context.booking_conflict) {
            window.StudioDialogs.notice(<?= json_encode(lang('Finance.bookingConflict')) ?>);
            return;
        }
        const receipt = context.reversible?.[paymentId];
        if (!waiver && !receipt) {
            window.StudioDialogs.notice(context.ownership_excluded?.includes(Number(paymentId))
                ? <?= json_encode(lang('ReceiptLink.ownDayOnly')) ?>
                : <?= json_encode(lang('Finance.nothingToReverse')) ?>);
            return;
        }
        const due = context.facts?.due;
        const after = waiver ? '0.00' : reversedDue(due, context.facts?.patient_credit, receipt.amount);
        if (context.currency !== financeBaseCurrency || Number(context.finance_id) !== invoiceId
            || !/^\d+\.\d{2}$/.test(due) || !after) throw Error('Invalid settlement preview');
        if (waiver && due === '0.00') {
            window.StudioDialogs.notice(<?= json_encode(lang('Finance.noBalanceToWaive')) ?>);
            return;
        }
        const isolate = value => '\u2066' + value + '\u2069';
        const money = value => isolate(value + ' ' + context.currency);
        const details = [correctionPatient.map(value => '\u2068' + value + '\u2069').concat(isolate(context.transaction_id)).join(' · ')];
        if (!waiver) {
            const date = receipt.date ? (window.formatClinicDateFromIso?.(receipt.date) || receipt.date) : <?= json_encode(lang('Finance.unknown')) ?>;
            details.push([isolate(date), receipt.method, money(receipt.amount), paymentReference(paymentId)].filter(Boolean).join(' · '));
        }
        details.push(<?= json_encode(lang('Finance.dueBeforeCorrection')) ?> + ' ' + money(due)
            + ' · ' + <?= json_encode(lang('Finance.dueAfterCorrection')) ?> + ' ' + money(after));
        const reason = await window.StudioDialogs.reason(
            waiver ? <?= json_encode(lang('Finance.confirmCloseBalance')) ?> : <?= json_encode(lang('Finance.reverseRemainder')) ?>,
            waiver ? <?= json_encode(lang('Finance.correctionReason')) ?> : <?= json_encode(lang('Finance.voidReasonPrompt')) ?>, {
                title: waiver ? <?= json_encode(lang('Finance.closeBalanceCredit')) ?> : <?= json_encode(lang('Finance.voidPayment')) ?>,
                cancelLabel: <?= json_encode(lang('Finance.keepOriginal')) ?>,
                confirmLabel: waiver ? <?= json_encode(lang('Finance.closeBalanceCredit')) ?> : <?= json_encode(lang('Finance.confirmReceiptVoid')) ?>,
                requiredMessage: <?= json_encode(lang('Finance.correctionReasonRequired')) ?>,
                reasonLimit: 2000,
                reasonChoices: waiver
                    ? [<?= json_encode(lang('Finance.approvedWaiver')) ?>, <?= json_encode(lang('Finance.hardshipWaiver')) ?>]
                    : [<?= json_encode(lang('Finance.voidDuplicate')) ?>, <?= json_encode(lang('Finance.voidNotReceived')) ?>],
                subject: details.join('\n'),
                destructive: true
            });
        if (reason === null) {
            cancelled = true;
            return;
        }
        const formData = new FormData();
        formData.append(waiver ? 'reason' : 'notes', reason);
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
            correctionLocked = false;
            if (cancelled && (waiver ? trigger?.hasAttribute('data-finance-close-balance') : trigger?.dataset.financeVoidPayment === String(paymentId))) {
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
