<dialog id="<?= esc($providerPayoutModalId) ?>" class="fr-modal hidden" data-finance-modal-root="<?= esc($providerPayoutModalId) ?>" role="dialog" aria-modal="true" aria-labelledby="<?= esc($providerPayoutModalId) ?>Title" aria-describedby="<?= esc($providerPayoutModalId) ?>Description">
            <div class="finance-inline-modal-backdrop" data-finance-close="<?= esc($providerPayoutModalId) ?>"></div>
            <div  data-finance-close-self="<?= esc($providerPayoutModalId) ?>">
                <div class="finance-inline-modal-panel" data-finance-panel>
                    <div class="finance-inline-modal-header">
                        <div>
                            <span class="finance-inline-modal-kicker">

                                <span><?= esc($providerPayoutUi['kicker']) ?></span>
                            </span>
                            <h4 id="<?= esc($providerPayoutModalId) ?>Title" ><?= esc($providerPayoutUi['action']) ?></h4>
                            <p id="<?= esc($providerPayoutModalId) ?>Description"><?= esc(lang('Studio.financeProviderHelp')) ?></p>
                        </div>
                        <button type="button"  data-finance-close="<?= esc($providerPayoutModalId) ?>">
                            <?= esc(lang('Studio.close')) ?>
                        </button>
                    </div>
                    <form class="finance-inline-modal-form provider-payout-payment-form"
                          data-allocation-reference="<?= \App\Services\FinanceSettlementRequestService::allocationReference($providerPayout) ?>"
                          data-url="<?= esc(base_url('finance/payouts/' . (int) $providerPayout['id'] . '/payments')) ?>" data-finance-modal-close="<?= esc($providerPayoutModalId) ?>">
                        <?= csrf_field() ?>
<div class="finance-task-body" tabindex="-1">
<div class="finance-task-feedback" role="status" aria-live="polite" hidden><p></p><a class="button secondary" data-finance-reconcile href="<?= esc(workflow_context_url('finance/'.(int) $finance['id'], $return_to ?? null).'#provider-allocation-'.(int) $providerPayout['id'], 'attr') ?>" hidden><?= esc(lang('Studio.financeCheckHistory')) ?></a></div>
                        <div >
                            <div >
                                <div >
                                    <p ><?= esc($providerPayoutUi['kicker']) ?></p>
                                    <h5><bdi><?= esc($providerDisplayName) ?></bdi> · <?= esc(lang('Studio.reviewAllocation')) ?> <?= (int) $providerPayout['id'] ?></h5>
                                    <p >
                                        <?= esc(lang('Finance.financeTransaction')) ?>:
                                        <span ><?= esc($finance['transaction_id'] ?? ('#' . ($finance['id'] ?? ''))) ?></span>
                                    </p>
                                </div>
                                <div class="fr-field-grid">
                                    <div >
                                        <p ><?= esc($providerPayoutUi['doctorShare']) ?></p>
                                        <p data-settlement-fact="total" dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($providerPayout['provider_share_amount'] ?? 0, $providerPayout['currency'] ?? null)) ?></p>
                                    </div>
                                    <div >
                                        <p ><?= esc($providerPayoutUi['paid']) ?></p>
                                        <p data-settlement-fact="paid" dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($providerPayout['provider_paid_amount'] ?? 0, $providerPayout['currency'] ?? null)) ?></p>
                                    </div>
                                    <div >
                                        <p ><?= esc($providerPayoutUi['left']) ?></p>
                                        <p data-settlement-fact="due" dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($providerBalanceDue, $providerPayout['currency'] ?? null)) ?></p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="finance-inline-modal-grid finance-inline-modal-grid-3">
                            <div class="fr-field">
                                <label for="<?= esc($providerPayoutModalId) ?>Field1" >

                                    <span><?= esc($ui['amountRequired']) ?></span>
                                </label>
                                <input id="<?= esc($providerPayoutModalId) ?>Field1" type="number" name="amount" step="0.01" min="0.01" max="<?= esc($providerPayoutAmountValue) ?>" value="<?= esc($providerPayoutAmountValue) ?>" class="finance-show-input" placeholder="0.00" required>
                            </div>
                            <div class="fr-field">
                                <label for="<?= esc($providerPayoutModalId) ?>Field2" >

                                    <span><?= esc($ui['methodRequired']) ?></span>
                                </label>
                                <div >
                                    <select id="<?= esc($providerPayoutModalId) ?>Field2" name="payment_method" class="provider-payout-method-input finance-show-select finance-modal-select" data-searchable-select data-minimum-input-length="0" data-allow-clear="false" data-placeholder="<?= esc(lang('Finance.paymentMethod')) ?>">
                                        <option value="cash"><?= lang('Finance.cash') ?></option>
                                        <option value="card"><?= lang('Finance.card') ?></option>
                                        <option value="bank_transfer"><?= lang('Finance.bankTransferShort') ?></option>
                                        <option value="check"><?= lang('Finance.check') ?></option>
                                        <option value="other"><?= lang('Finance.other') ?></option>
                                    </select>
                                    <div >

                                    </div>
                                </div>
                            </div>
                            <div class="fr-field">
                                <label for="<?= esc($providerPayoutModalId) ?>Field3" >

                                    <span><?= lang('Finance.dateRequired') ?></span>
                                </label>
                                <input id="<?= esc($providerPayoutModalId) ?>Field3" type="text" name="paid_date" data-clinic-date="1" value="<?= esc(date('Y-m-d')) ?>" class="finance-show-input">
                            </div>
                        </div>
                        <div class="finance-inline-modal-grid">
                            <div class="provider-payout-liquidity-account-field hidden fr-field">
                                <label for="<?= esc($providerPayoutModalId) ?>Field4" >

                                    <span><?= lang('Finance.paidFromAccount') ?></span>
                                </label>
                                <div >
                                    <select id="<?= esc($providerPayoutModalId) ?>Field4" name="liquidity_account" class="finance-show-select finance-modal-select" data-searchable-select data-minimum-input-length="0" data-allow-clear="false" data-placeholder="<?= esc(lang('Finance.paidFromAccount')) ?>">
                                        <option value="bank"><?= esc(($check_outgoing_liquidity_options ?? [])['bank'] ?? 'Bank') ?></option>
                                        <option value="undeposited_checks"><?= esc(($check_outgoing_liquidity_options ?? [])['undeposited_checks'] ?? 'Checks on Hand') ?></option>
                                    </select>
                                    <div >

                                    </div>
                                </div>
                                <p ><?= lang('Finance.checkOutgoingAccountHelp') ?></p>
                            </div>
                        </div>
                        <div class="fr-field">
                            <label for="<?= esc($providerPayoutModalId) ?>Field5" >

                                <span><?= esc($providerPayoutUi['historyNotes']) ?></span>
                            </label>
                            <textarea id="<?= esc($providerPayoutModalId) ?>Field5" name="notes" rows="2" class="finance-show-input" placeholder="<?= esc($ui['optionalNote']) ?>"></textarea>
                        </div>
                        </div><div class="finance-inline-modal-actions">
                            <button type="button" data-finance-close="<?= esc($providerPayoutModalId) ?>" >
                                <span><?= esc(lang('Finance.cancel')) ?></span>
                            </button>
                            <button type="submit" class="button secondary">
                                <?= esc($providerPayoutUi['save']) ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </dialog>
