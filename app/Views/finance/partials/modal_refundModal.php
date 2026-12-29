<dialog id="refundModal" class="fr-modal hidden" data-finance-modal-root="refundModal" role="dialog" aria-modal="true" aria-labelledby="refundModalTitle" aria-describedby="refundModalDescription">
        <div class="finance-inline-modal-backdrop" data-finance-close="refundModal"></div>
        <div  data-finance-close-self="refundModal">
            <div class="finance-inline-modal-panel" data-finance-panel>
                <div class="finance-inline-modal-header">
                    <div>
                        <span class="finance-inline-modal-kicker finance-inline-modal-kicker-danger">
                            <span><?= esc($ui['refundKicker']) ?></span>
                        </span>
                        <h4 id="refundModalTitle" ><?= esc(lang('Finance.refundAction')) ?></h4>
                        <p id="refundModalDescription"><?= esc(lang('Finance.refundImpact')) ?></p>
                    </div>
                    <button type="button" autofocus data-finance-close="refundModal">
                        <?= esc(lang('Studio.close')) ?>
                    </button>
                </div>
                <form id="invoiceRefundForm" class="finance-inline-modal-form" data-invoice-record="<?= (int) $finance['id'] ?>" data-booking-currency="<?= esc($baseCurrency, 'attr') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="expected_receipt_id" value="" data-expected-receipt-id>
<div class="finance-task-body" tabindex="-1"><?php $financeTaskKind='refund';include APPPATH.'Views/finance/partials/settlement_context.php'; ?>
<div class="finance-task-feedback" role="status" aria-live="polite" hidden><p></p><a class="button secondary" data-finance-reconcile href="<?= esc(workflow_context_url('finance/'.(int)$finance['id'].'?review=payments', $return_to ?? '').'#payment-history','attr') ?>" hidden><?= esc(lang('Studio.closeAndReviewReceipts')) ?></a></div>
                    <p class="rl-notice rl-notice--restricted" role="status" data-targeted-receipt-stale hidden><?= esc(lang('ReceiptLink.selectedReceiptStale')) ?></p>
                    <div class="fr-field">
                        <label for="refundReceipt"><?= esc(lang('Finance.refundReceiptLimit')) ?></label>
                        <select id="refundReceipt" class="finance-show-select finance-modal-select" name="related_payment_id" required aria-describedby="refundReceiptDetails">
                            <option value=""><?= esc(lang('Finance.selectRefundReceipt')) ?></option>
                        </select>
                        <bdi id="refundReceiptDetails" dir="ltr" hidden></bdi>
                    </div>
                    <div class="finance-inline-modal-grid">
                        <div class="fr-field">
                            <label for="refundModalField1" >
                                <span><?= esc($ui['amountRequired']) ?></span>
                            </label>
                            <div >
                                <input id="refundModalField1" type="number" inputmode="decimal" dir="ltr" data-receipt-amount name="<?= $supportsPaymentExchangeFields ? 'amount_original' : 'amount' ?>" step="0.01" min="0.01"
                                       class="finance-show-input"
                                       placeholder="0.00" required>
                            </div>
                        </div>
                        <div class="fr-field">
                            <label for="refundModalField2" >
                                <span><?= lang('Finance.currency') ?></span>
                            </label>
                            <div >
                                <select id="refundModalField2" name="currency" data-settlement-currency class="finance-show-select finance-modal-select" data-searchable-select data-minimum-input-length="0" data-allow-clear="false" data-placeholder="<?= esc(lang('Finance.currency')) ?>">
                                    <?php foreach (($currency_options ?? [$baseCurrency]) as $currencyOption): ?>
                                        <option value="<?= esc($currencyOption) ?>" <?= $currencyOption === $baseCurrency ? 'selected' : '' ?>><?= esc($currencyOption) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="finance-inline-modal-grid finance-inline-modal-grid-3" data-settlement-fx>
                        <div class="fr-field">
                            <label for="refundModalField3" >
                                <span><?= lang('Finance.exchangeRate') ?></span>
                            </label>
                            <div >
                                <input id="refundModalField3" type="number" inputmode="decimal" dir="ltr" name="exchange_rate" data-settlement-rate step="0.01" min="0.01" value="1.00"
                                       class="finance-show-input">
                            </div>
                        </div>
                        <div class="fr-field">
                            <label for="refundModalBaseAmount">
                                <span><?= lang('Finance.amountBase') ?> (<?= esc($baseCurrency) ?>)</span>
                            </label>
                            <div >
                                <input id="refundModalBaseAmount" type="text" data-settlement-base readonly
                                       class="finance-show-input"
                                       value="0.00">
                            </div>
                        </div>
                    </div>
                    <div class="finance-inline-modal-grid">
                        <div class="fr-field">
                            <label for="refundModalField4"><?= esc(lang('Finance.refundMethod')) ?></label>
                            <select id="refundModalField4" name="payment_method" class="finance-show-select finance-modal-select" required>
                                <option value=""><?= esc(lang('UI.patientSelect')) ?></option>
                                <?php
                                $refundTreasury = new \App\Services\FinanceTreasuryService();
                                foreach (['cash', 'card', 'bank_transfer', 'check', 'other'] as $method):
                                    $accounts = array_filter($refundTreasury::ACCOUNTS, static fn(string $account): bool =>
                                        $refundTreasury->isCompatibleLiquidityAccount($method, 'out', $account, 'refund'));
                                ?>
                                    <option value="<?= esc($method, 'attr') ?>" data-accounts="<?= esc(implode(' ', $accounts), 'attr') ?>">
                                        <?= esc(lang('Finance.' . ($method === 'bank_transfer' ? 'bankTransferShort' : $method))) ?>
                                    </option>
                                <?php endforeach ?>
                            </select>
                        </div>
                        <div class="fr-field">
                            <label for="refundAccount"><?= esc(lang('Finance.paidFromAccount')) ?></label>
                            <select id="refundAccount" name="liquidity_account" class="finance-show-select finance-modal-select" required aria-describedby="refundAccountHelp">
                                <option value=""><?= esc(lang('UI.patientSelect')) ?></option>
                                <?php foreach (($liquidity_account_options ?? []) as $key => $label): ?>
                                    <option value="<?= esc($key, 'attr') ?>"><?= esc($label) ?></option>
                                <?php endforeach ?>
                            </select>
                            <p id="refundAccountHelp"><?= esc(lang('Finance.selectRefundAccount')) ?></p>
                        </div>
                    </div>
                    <div class="fr-field">
                        <label for="refundModalField5"><?= esc(lang('Finance.dateRequired')) ?></label>
                        <input id="refundModalField5" type="text" name="payment_date" data-clinic-date="1" required
                               value="<?= esc($clinic_today ?? '', 'attr') ?>" class="finance-show-input">
                    </div>
                    <div class="fr-field">
                        <label for="refundModalField6"><?= esc(lang('Finance.correctionReason')) ?></label>
                        <textarea id="refundModalField6" name="notes" rows="2" required maxlength="2000"
                            data-reason-choices="<?= esc(json_encode([lang('Finance.refundOverpaid'), lang('Finance.refundCancelled')]), 'attr') ?>"
                            data-required-message="<?= esc(lang('Finance.correctionReasonRequired'), 'attr') ?>"></textarea>
                    </div>
                    </div>
                    <div class="receipt-preview" role="status" aria-atomic="true" hidden data-receipt-preview>
                        <span><?= esc(lang('Finance.dueBeforeCorrection')) ?> <bdi dir="ltr" data-settlement-fact="due"></bdi></span>
                        <span><?= esc(lang('Finance.refundAfterDue')) ?> <bdi dir="ltr" data-refund-due></bdi></span>
                    </div>
                    <div class="finance-inline-modal-actions">
                        <button type="button" data-finance-close="refundModal" >
                            <span><?= esc(lang('Finance.cancel')) ?></span>
                        </button>
                        <button type="submit" class="button secondary">
                            <?= esc(lang('Finance.confirmRefund')) ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>
