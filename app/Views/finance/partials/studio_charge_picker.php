<?php
$chargeLines = $clinical_charge_lines ?? [];
$selectedIds = \App\Services\ClinicalChargeLineService::selectionIds(
    old('clinical_charge_line_ids', $selected_clinical_charge_line_ids ?? [], false)
) ?? [];
$isRtl = !empty($is_rtl);
?>
<?php if (!empty($chargeLines)): ?>
    <section class="finance-charge-picker" data-clinical-charge-picker data-currency-error="<?= esc(lang('Finance.chargeCurrencyMismatch'), 'attr') ?>">
        <div >
            <div>
                <p ><?= esc(lang('Finance.billClinicalWork')) ?></p>
            </div>
            <span  data-clinical-charge-total>0.00</span>
        </div>
        <div >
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
                <label class="finance-charge-choice">
                    <input type="checkbox"
                           name="clinical_charge_line_ids[]"
                           value="<?= $lineId ?>"

                           data-clinical-charge-line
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
