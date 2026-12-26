<?php
$drawer = !empty($drawerChargePicker);
$chargeLines = $clinical_charge_lines ?? [];
$selectedIds = $picker['ids'];
$quote = $picker['quote'];
?>
<input type="hidden" name="source_modal" value="<?= esc($picker['source'], 'attr') ?>">
<?php if ($picker['requiresSelection'] || $chargeLines): ?>
    <section class="<?= $drawer ? 'context-charge-picker' : 'finance-charge-picker' ?>" data-clinical-charge-picker data-reselect="<?= (int) $picker['requiresSelection'] ?>" data-currency-error="<?= esc(lang('Finance.chargeSelectionUnavailable'), 'attr') ?>">
        <p role="alert" class="booking-warning" data-charge-warning <?= $picker['blocked'] ? '' : 'hidden' ?>>
            <?= esc(lang('Finance.chargeSelectionUnavailable')) ?>
            <a href="<?= esc(base_url('finance/create?' . http_build_query([
                'patient_id' => (int) $patientId, 'transaction_type' => 'invoice', 'return_to' => $return_to ?? null,
            ])), 'attr') ?>"><?= esc(lang('Finance.startManualInvoice')) ?></a>
        </p>
        <div >
            <div>
                <p ><?= esc(lang('Finance.billClinicalWork')) ?></p>
            </div>
            <span  data-clinical-charge-total><?= $quote ? esc($quote['currency'] . ' ' . number_format($quote['total'], 2, '.', '')) : '' ?></span>
        </div>
        <div class="<?= $drawer ? 'context-field-stack' : '' ?>">
            <?php foreach ($chargeLines as $line): ?>
                <?php
                $lineId = (int) ($line['id'] ?? 0);
                $amount = (float) ($line['net_production_amount'] ?? 0);
                $currency = (string) ($line['currency'] ?? '');
                $label = (string) ($line['procedure_name'] ?? lang('Finance.clinicalChargeLine'));
                $meta = array_filter([
                    !empty($line['treatment_number']) ? $line['treatment_number'] : null,
                    !empty($line['tooth_numbers']) ? (lang('Treatment.tooth_number_short') . ': ' . $line['tooth_numbers']) : null,
                    !empty($line['service_date']) ? formatDate($line['service_date']) : null,
                ]);
                ?>
                <label class="<?= $drawer ? '' : 'finance-charge-choice' ?>">
                    <input type="checkbox"
                           name="clinical_charge_line_ids[]"
                           value="<?= $lineId ?>"

                           data-clinical-charge-line
                           <?php if ((float)($line['discount_amount'] ?? 0) > 0): ?>data-discounted="1"<?php endif ?>
                           <?= in_array($currency, \App\Services\ClinicalChargeLineService::CURRENCIES, true) ? '' : 'disabled data-unsupported-unit' ?>
                           data-amount="<?= esc(number_format(max(0, $amount), 2, '.', '')) ?>"
                           data-currency="<?= esc($currency) ?>"
                           data-label="<?= esc($label, 'attr') ?>"
                           <?= in_array($currency, \App\Services\ClinicalChargeLineService::CURRENCIES, true) && in_array($lineId, $selectedIds, true) ? 'checked' : '' ?>>
                    <span >
                        <span ><?= esc($label) ?></span>
                        <?php if ($meta): ?>
                            <span ><?= esc(implode(' · ', $meta)) ?></span>
                        <?php endif; ?>
                    </span>
                    <span  dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($amount, $currency)) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <p ><?= esc(lang('Finance.billClinicalWorkServerOwned')) ?></p>
    </section>
<?php endif; ?>
