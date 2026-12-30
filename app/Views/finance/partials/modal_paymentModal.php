<?php
$receiptFields = $isInvoice ? ($receiptDraft['draft'] ?? []) : [];
$receiptMethods = ['cash', 'card', 'bank_transfer', 'check', 'other'];
$needsMethod = $isInvoice && isset($receiptDraft) && !in_array($receiptFields['payment_method'] ?? '', $receiptMethods, true);
$receiptUnit = $receiptFields['currency'] ?? $baseCurrency;
$receiptMismatch = $receiptFields && ($receiptDraft['base'] !== $baseCurrency
    || !in_array($receiptUnit, $currency_options ?? [$baseCurrency], true)
    || (!$supportsPaymentExchangeFields && $receiptUnit !== $baseCurrency));
if ($receiptMismatch) {
    $receiptFields = [];
    $needsMethod = true;
    $receiptUnit = $baseCurrency;
}
?>
<dialog id="paymentModal" class="fr-modal hidden" data-finance-modal-root="paymentModal" role="dialog" aria-modal="true" aria-labelledby="paymentModalTitle" aria-describedby="paymentModalDescription">
        <div class="finance-inline-modal-backdrop" data-finance-close="paymentModal"></div>
        <div  data-finance-close-self="paymentModal">
            <div class="finance-inline-modal-panel" data-finance-panel>
                <div class="finance-inline-modal-header">
                    <div>
                        <h4 id="paymentModalTitle" ><?= esc($ui['recordPayment']) ?></h4>
                        <p id="paymentModalDescription"><?= esc(lang($isInvoice ? 'Finance.checkReceiptMethod' : 'Studio.financePaymentHelp')) ?>
                            <?php if ($isInvoice && !empty($sourceReviewRequired)): ?>
                                <strong class="money-warning"><?= esc(lang('Finance.sourceReviewRequired')) ?></strong>
                            <?php endif ?>
                        </p>
                    </div>
                    <button type="button"  data-finance-close="paymentModal">
                        <?= esc(lang('Studio.close')) ?>
                    </button>
                </div>
                <form id="invoicePaymentForm" class="finance-inline-modal-form" data-invoice-record="<?= (int) $finance['id'] ?>" data-booking-currency="<?= esc($baseCurrency, 'attr') ?>"
                      <?php if ($isInvoice && !empty($currentInvoice['eligible']) && !isset($receiptDraft) && empty($creditOffer)
                          && empty($settlementReview) && empty($settlementNotice) && empty($reviewPayments)): ?>data-suggest-due="1"<?php endif ?>
                      <?php if ($isInvoice && !empty($receiptDraft['invoice_version'])): ?>
                          data-receipt-version="<?= esc($receiptDraft['invoice_version'], 'attr') ?>"
                      <?php endif ?>>
                    <?= csrf_field() ?>
                    <?php if (isset($salaryGroup)): ?>
                        <input type="hidden" name="salary_group" value="<?= esc($salaryGroup, 'attr') ?>">
                    <?php endif; ?>
<div class="finance-task-body" tabindex="-1"><?php $financeTaskKind='payment';include APPPATH.'Views/finance/partials/settlement_context.php'; ?>
<?php if (!empty($creditOffer)): ?>
    <?= view('finance/partials/credit_offer', ['offer'=>$creditOffer + ['modal'=>true]]) ?>
<?php endif ?>
<div class="finance-task-feedback" role="status" aria-live="polite" hidden><p></p><a class="button secondary" data-finance-reconcile href="<?= esc(workflow_context_url('finance/'.(int)$finance['id'].'?review=payments', $return_to ?? '').'#payment-history','attr') ?>" hidden><?= esc(lang('Studio.closeAndReviewReceipts')) ?></a></div>
                    <?php if (!empty($receiptDraft['expired'])): ?>
                        <p class="money-warning" role="alert"><?= esc(lang('ReceiptHandoff.expired')) ?></p>
                    <?php elseif ($receiptMismatch): ?>
                        <p class="money-warning" role="alert"><?= esc(lang('ReceiptHandoff.changed')) ?></p>
                    <?php endif ?>
                    <div class="finance-inline-modal-grid receipt-amount-row">
                        <div class="fr-field">
                            <label for="paymentModalField1" >
                                <span><?= esc($isInvoice ? lang('Finance.paymentReceivedAmount') : $ui['amountRequired']) ?></span>
                            </label>
                            <div >
                                <input id="paymentModalField1" type="number" inputmode="decimal" dir="ltr" data-receipt-amount name="<?= $supportsPaymentExchangeFields ? 'amount_original' : 'amount' ?>" step="0.01" min="0.01"
                                       class="finance-show-input"
                                       placeholder="0.00" required value="<?= esc($receiptFields['amount_original'] ?? '', 'attr') ?>">
                            </div>
                        </div>
                        <div class="fr-field">
                            <label for="paymentModalField2" >
                                <span><?= lang('Finance.currency') ?></span>
                            </label>
                            <div >
                                <select id="paymentModalField2" name="currency" data-settlement-currency class="finance-show-select finance-modal-select" data-placeholder="<?= esc(lang('Finance.currency')) ?>">
                                    <?php foreach (($currency_options ?? [$baseCurrency]) as $currencyOption): ?>
                                        <option value="<?= esc($currencyOption) ?>" <?= $currencyOption === $receiptUnit ? 'selected' : '' ?>><?= esc($currencyOption) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="finance-inline-modal-grid finance-inline-modal-grid-3" data-settlement-fx>
                        <div class="fr-field">
                            <label for="paymentModalField3" >
                                <span><?= lang('Finance.exchangeRate') ?></span>
                            </label>
                            <div >
                                <input id="paymentModalField3" type="number" inputmode="decimal" dir="ltr" name="exchange_rate" data-settlement-rate step="0.01" min="0.01" value="<?= esc($receiptFields['exchange_rate'] ?? '1.00', 'attr') ?>"
                                       class="finance-show-input">
                            </div>
                        </div>
                        <div class="fr-field">
                            <label for="paymentModalBaseAmount">
                                <span><?= lang('Finance.amountBase') ?> (<?= esc($baseCurrency) ?>)</span>
                            </label>
                            <div >
                                <input id="paymentModalBaseAmount" type="text" data-settlement-base readonly
                                       class="finance-show-input"
                                       value="0.00">
                            </div>
                        </div>
                    </div>
                    <?php if ($isInvoice): ?>
                        <fieldset class="receipt-methods">
                            <legend><?= esc($ui['methodRequired']) ?></legend>
                            <div>
                            <?php
                            $treasury = new \App\Services\FinanceTreasuryService();
                            foreach ($receiptMethods as $method):
                                $compatible = array_filter($treasury::ACCOUNTS, static fn(string $account): bool =>
                                    $treasury->isCompatibleLiquidityAccount($method, 'in', $account, 'invoice'));
                                $default = $treasury->normalizeLiquidityAccount($method, 'in', null, 'invoice');
                                $receivingAccount = count($compatible) === 1 && in_array($default, $compatible, true)
                                    ? ($liquidity_account_options[$default] ?? null) : null;
                            ?>
                                <label>
                                    <input type="radio" name="payment_method" required value="<?= esc($method, 'attr') ?>"
                                        <?= !$needsMethod && ($receiptFields['payment_method'] ?? 'cash') === $method ? 'checked' : '' ?>
                                        <?php if ($receivingAccount): ?>data-receiving-account="<?= esc($receivingAccount, 'attr') ?>"<?php endif ?>>
                                    <?= esc(lang('Finance.' . ($method === 'bank_transfer' ? 'bankTransferShort' : $method))) ?>
                                </label>
                            <?php endforeach ?>
                            </div>
                        </fieldset>
                    <?php endif ?>
                    <div class="finance-inline-modal-grid">
                        <?php if ($isInvoice): ?>
                            <p id="paymentReceivingAccount" aria-live="polite" aria-atomic="true" hidden>
                                <?= esc(lang('Finance.receivingAccount')) ?> · <strong data-receiving-account-label></strong>
                            </p>
                        <?php else: ?>
                            <div class="fr-field">
                                <label for="paymentModalField4"><?= esc($ui['methodRequired']) ?></label>
                                <select id="paymentModalField4" name="payment_method" required class="finance-show-select finance-modal-select">
                                    <?php foreach ($receiptMethods as $method): ?>
                                        <option value="<?= esc($method, 'attr') ?>"><?= esc(lang('Finance.' . ($method === 'bank_transfer' ? 'bankTransferShort' : $method))) ?></option>
                                    <?php endforeach ?>
                                </select>
                            </div>
                        <?php endif ?>
                        <?php if ($isExpense): ?>
                        <div class="hidden fr-field" id="settlementLiquidityAccountField">
                            <label for="settlementLiquidityAccount" >
                                <span><?= lang('Finance.paidFromAccount') ?></span>
                            </label>
                            <div >
                                <select id="settlementLiquidityAccount" name="liquidity_account" class="finance-show-select finance-modal-select" required>
                                    <?php foreach (($liquidity_account_options ?? []) as $key => $label): ?>
                                        <option value="<?= esc($key) ?>"><?= esc($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php include APPPATH.'Views/finance/partials/expense_funding.php'; ?>
                        </div>
                        <?php endif; ?>
                        <div class="fr-field">
                            <label for="paymentModalField6" >
                                <span><?= lang('Finance.dateRequired') ?></span>
                            </label>
                            <div >
                                <input id="paymentModalField6" type="text" dir="ltr" name="payment_date" data-clinic-date="1" required value="<?= esc($receiptFields['paid_date'] ?? $clinic_today ?? date('Y-m-d'), 'attr') ?>"
                                       class="finance-show-input">
                            </div>
                        </div>
                    </div>
                    <div class="fr-field">
                        <label for="paymentModalField7" >
                            <span><?= lang('Finance.notes') ?></span>
                        </label>
                        <div >
                            <textarea id="paymentModalField7" name="notes" rows="2"
                                      placeholder="<?= esc($ui['optionalNote']) ?>"><?= esc($receiptFields['notes'] ?? '') ?></textarea>
                        </div>
                    </div>
                    </div>
                    <?php if ($isInvoice): ?>
                        <div class="receipt-preview" role="status" aria-atomic="true" hidden data-receipt-preview>
                            <span><?= esc(lang('Finance.previewDue')) ?><small><?= esc(lang('Finance.previewNotSaved')) ?></small></span>
                            <bdi dir="ltr"></bdi>
                        </div>
                    <?php endif ?>
                    <div class="finance-inline-modal-actions">
                        <?php if ($isInvoice && !empty($receiptDraft['back'])): ?>
                            <button type="button" data-receipt-back="<?= esc($receiptDraft['back'], 'attr') ?>">
                                <?= esc(lang('ReceiptHandoff.back')) ?>
                            </button>
                        <?php endif ?>
                        <button type="submit" class="button primary">
                            <?= esc($isInvoice ? lang('ReceiptLink.confirmPayment') : $ui['savePayment']) ?>
                            <?php if ($isInvoice): ?><bdi dir="ltr" data-confirm-amount></bdi><?php endif ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>
