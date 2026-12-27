<?php
$bill = static fn(string $key) => esc(lang('Studio.platform' . $key));
$old = static function (string $key, string $fallback = ''): string {
    $raw = old($key, $fallback, false);
    return is_scalar($raw) ? (string) $raw : $fallback;
};
$lineItems = json_decode($old('line_items_json'), true);
if (!is_array($lineItems) || !$lineItems || !array_is_list($lineItems)) {
    $lineItems = [['description'=>'', 'quantity'=>1, 'unit_price'=>0]];
}
$itemJson = json_encode($lineItems, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
?>
<input type="hidden" name="invoice_form_key" value="<?= esc($invoiceKey, 'attr') ?>">
<div class="platform-invoice-compose" data-line-empty="<?= $bill('DescribeFreeItem') ?>">
    <div class="platform-invoice-compose-main">
        <section class="form-section">
            <header><h2><?= $bill('BillingRecipient') ?></h2></header>
            <div class="platform-invoice-identity">
                <div class="form-field">
                    <label for="clinic_id"><?= $bill('Clinic') ?> *</label>
                    <?= view('control_plane/partials/directory_select', [
                        'fieldId'=>'clinic_id', 'fieldName'=>'clinic_id', 'choices'=>$clinics,
                        'selectedId'=>(int) $old('clinic_id', (string) ($selectedClinic ?? '')), 'required'=>true,
                        'emptyLabel'=>lang('Studio.chooseOption'), 'pickerLabel'=>'Studio.platformClinicPicker',
                    ]) ?>
                </div>
                <?php foreach (['issue_date'=>'IssueDate', 'due_date'=>'DueDate'] as $field=>$label): ?>
                    <div class="form-field">
                        <label for="<?= $field ?>"><?= $bill($label) ?> *</label>
                        <input type="date" id="<?= $field ?>" name="<?= $field ?>" required
                               value="<?= esc($old($field, date('Y-m-d')), 'attr') ?>">
                    </div>
                <?php endforeach ?>
            </div>
        </section>
        <section class="form-section">
            <header class="platform-billing-section-heading">
                <h2 id="invoice-lines" tabindex="-1"><?= $bill('InvoiceItems') ?></h2>
            </header>
            <input type="hidden" id="lineItemsPayload" name="line_items_json" data-track-edits
                   value="<?= esc($itemJson, 'attr') ?>">
            <div id="lineItemsBody"></div>
            <template id="invoice-line-template">
                <fieldset class="platform-invoice-item">
                    <legend><?= $bill('InvoiceItem') ?> <bdi data-line-number></bdi></legend>
                    <label class="form-field">
                        <span><?= $bill('ItemDescription') ?></span>
                        <input type="text" dir="auto" data-line-field="description">
                    </label>
                    <label class="form-field">
                        <span><?= $bill('Quantity') ?></span>
                        <input type="text" dir="ltr" inputmode="numeric" data-line-field="quantity" required pattern="[0-9]+">
                    </label>
                    <label class="form-field">
                        <span><?= $bill('UnitPrice') ?></span>
                        <input type="text" dir="ltr" inputmode="decimal" data-line-field="unit_price" required
                               pattern="[0-9]+(?:\.[0-9]{1,2})?|\.[0-9]{1,2}">
                    </label>
                    <span class="platform-item-total"><?= $bill('InvoiceTotal') ?> <strong dir="ltr" data-line-total>—</strong></span>
                    <button class="button secondary" type="button" data-line-remove><?= $bill('RemoveItem') ?></button>
                </fieldset>
            </template>
            <button class="button secondary" type="button" data-line-add><?= $studioIcon('plus') ?> <?= $bill('AddItem') ?></button>
        </section>
        <details class="form-section platform-compose-notes" <?= $old('notes') !== '' || $old('private_notes') !== '' ? 'open' : '' ?>>
            <summary><?= esc(lang('Finance.notes')) ?></summary>
            <div class="form-grid">
                <?php foreach (['notes'=>'PublicNotes', 'private_notes'=>'PrivateNotes'] as $field=>$label): ?>
                    <div class="form-field">
                        <label for="<?= $field ?>"><?= $bill($label) ?></label>
                        <textarea id="<?= $field ?>" name="<?= $field ?>" rows="3" dir="auto"><?= esc($old($field)) ?></textarea>
                    </div>
                <?php endforeach ?>
            </div>
        </details>
    </div>
    <aside class="form-section platform-invoice-composition-summary">
        <h2><?= $bill('InvoiceTerms') ?></h2>
        <div class="platform-invoice-currency-tax">
            <div class="form-field">
                <label for="currency"><?= esc(lang('Finance.currency')) ?></label>
                <input id="currency" name="currency" dir="ltr" value="<?= esc($old('currency', 'USD'), 'attr') ?>"
                       autocomplete="off" required maxlength="3" pattern="[a-zA-Z]{3}">
            </div>
            <div class="form-field">
                <label for="taxPercentage"><?= $bill('TaxRate') ?></label>
                <input id="taxPercentage" name="tax_percentage" type="text" dir="ltr" inputmode="decimal"
                       required pattern="[0-9]{1,3}(?:\.[0-9]{1,2})?|\.[0-9]{1,2}" value="<?= esc($old('tax_percentage', '0'), 'attr') ?>">
            </div>
        </div>
        <dl class="platform-invoice-totals">
            <?php foreach (['subtotalValue'=>'Subtotal', 'taxValue'=>'TaxAmount', 'totalValue'=>'InvoiceTotal'] as $id=>$label): ?>
                <div>
                    <dt><?= $bill($label) ?></dt>
                    <dd id="<?= $id ?>" dir="ltr" <?= $id === 'totalValue' ? 'aria-live="polite"' : '' ?>>—</dd>
                </div>
            <?php endforeach ?>
        </dl>
        <p class="platform-billing-explanation"><?= $bill('InvoiceCreateHelp') ?></p>
        <noscript><?= $bill('InvoiceScript') ?></noscript>
        <?php if (empty($composeDialog)): ?>
            <button class="button primary" type="submit"><?= $bill('InvoiceCreate') ?></button>
            <a class="button secondary" href="<?= esc($back ?? base_url('controlplane/invoices'), 'attr') ?>" data-form-cancel><?= esc(lang('Studio.cancel')) ?></a>
        <?php endif ?>
    </aside>
</div>
