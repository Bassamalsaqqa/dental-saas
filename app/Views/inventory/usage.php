<?php
helper('asset');
include APPPATH.'Views/layouts/partials/studio_icons.php';
$tr = static fn(string $key) => lang('Inventory.'.$key);
$missingTreatment = (string) ($draft['treatment_id'] ?? '') !== '' && !$treatmentOption;
$autoCost = (int) settings()->get('finance_auto_post_inventory_cogs', 1) === 1;
$search = static function (string $lookup, string $placeholder) use ($tr) { ?>
    data-studio-remote-picker
    data-url="<?= esc(base_url('inventory/usage?lookup='.$lookup), 'attr') ?>"
    data-placeholder="<?= esc($tr($placeholder), 'attr') ?>"
    data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
    data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
    data-search-empty="<?= esc(lang('Studio.listSummaryEmpty'), 'attr') ?>"
<?php };
$renderRow = static function (int|string $index, array $row) use ($tr, $studioIcon, $search, $stockOptions) {
    $itemId = (string) ($row['item_id'] ?? '');
    $item = $stockOptions[$itemId] ?? null;
?>
    <div class="usage-item-row" data-usage-row>
        <div class="form-field usage-item">
            <label for="usage-item-<?= $index ?>"><?= esc($tr('itemRequired')) ?></label>
            <select id="usage-item-<?= $index ?>" name="items[<?= $index ?>][item_id]" class="item-select" required
                    data-treatment-stock data-clear-on-search aria-describedby="usage-stock-<?= $index ?>"
                    <?php $search('stock', 'stockPick') ?>>
                <option value=""><?= esc($tr('selectItem')) ?></option>
                <?php if ($item): ?>
                    <option selected value="<?= (int) $item['id'] ?>" data-price="<?= esc($item['price'], 'attr') ?>"
                            data-quantity="<?= (int) $item['quantity'] ?>" data-warning="<?= esc($item['warning'], 'attr') ?>"><?= esc($item['text']) ?></option>
                <?php endif ?>
            </select>
            <div id="usage-stock-<?= $index ?>" role="status" class="usage-stock">
                <?php if ($itemId !== '' && !$item): ?>
                    <p data-stock-unavailable class="usage-warning"><?= esc($tr('usageStockChanged')) ?></p>
                <?php endif ?>
                <p data-stock-warning class="usage-warning" hidden></p>
                <a data-stock-batches target="_blank" rel="noopener" hidden><?= esc($tr('batchesLotsFoundation')) ?> <span class="sr-only"><?= esc(lang('Studio.opensNewTab')) ?></span></a>
            </div>
        </div>
        <div class="form-field usage-quantity">
            <label for="usage-qty-<?= $index ?>"><?= esc($tr('usageQuantity')) ?></label>
            <input id="usage-qty-<?= $index ?>" type="text" inputmode="numeric" pattern="[1-9][0-9]{0,9}" maxlength="10" dir="ltr"
                   name="items[<?= $index ?>][quantity]" value="<?= esc($row['quantity'] ?? '', 'attr') ?>"
                   class="quantity-input" aria-describedby="usage-error-<?= $index ?>" required>
            <p id="usage-error-<?= $index ?>" data-usage-error class="usage-warning" role="status" hidden></p>
        </div>
        <div class="usage-costs">
            <span><?= esc($tr('usageRemaining')) ?> <output data-stock-left dir="ltr">—</output></span>
            <span><?= esc($tr('unitCost')) ?> <bdi data-unit-cost>—</bdi></span>
            <span><?= esc($tr('totalCost')) ?> <bdi data-line-total>—</bdi></span>
        </div>
        <button class="icon-button usage-remove" type="button" data-remove-usage aria-label="<?= esc($tr('removeItem'), 'attr') ?>" hidden>
            <?= $studioIcon('close') ?>
        </button>
    </div>
<?php }; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['studio-forms', 'studio-directory', 'studio-records'] as $asset): ?>
    <link rel="stylesheet" href="<?= base_url("assets/css/$asset.css") ?>?v=<?= esc(asset_version("assets/css/$asset.css")) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<header class="page-title-row registration-heading">
    <h1><?= esc($tr('inventoryUsage')) ?></h1>
    <a class="button secondary" href="<?= esc(base_url($inventoryReturn), 'attr') ?>" data-form-cancel><?= esc(lang('Studio.back')) ?></a>
</header>
<?php if ($usageError): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" data-usage-failure><?= esc($usageError) ?></p>
<?php endif ?>
<form action="<?= base_url('inventory/record-usage') ?>" method="post" id="usageForm" class="studio-form"
      data-unsaved-form<?= !empty($draft) ? ' data-recovered' : '' ?> data-prevent-repeat data-pending-text="<?= esc($tr('recording'), 'attr') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="request_key" value="<?= esc($draft['request_key'] ?? bin2hex(random_bytes(24)), 'attr') ?>">
    <input type="hidden" name="return_to" value="<?= esc($inventoryReturn, 'attr') ?>">
    <section class="form-section usage-entry" aria-label="<?= esc($tr('itemsUsed'), 'attr') ?>">
        <div id="itemsContainer">
            <?php foreach ($usageRows as $index => $row) $renderRow($index, $row); ?>
        </div>
        <template id="usage-item-template"><?php $renderRow('new', []); ?></template>
        <footer class="usage-total">
            <button class="button secondary" type="button" id="addItem"><?= $studioIcon('plus') ?><?= esc(lang('Studio.addUsageItem')) ?></button>
            <p><?= esc($tr('usageEstimate')) ?> <output id="grandTotal" dir="ltr">—</output></p>
        </footer>
        <p class="usage-posting"><?= esc($tr($autoCost ? 'financeAutoPostEnabledDescription' : 'financeAutoPostDisabledDescription')) ?></p>
    </section>
    <section class="form-section">
        <div class="form-grid">
            <div class="form-field">
                <label for="usage_date"><?= esc($tr('usageDateRequired')) ?></label>
                <input type="date" name="usage_date" id="usage_date" min="1000-01-01" value="<?= esc($usageDate, 'attr') ?>" required>
            </div>
            <div class="form-field">
                <label for="treatment_id"><?= esc($tr('treatmentInformationOptional')) ?></label>
                <select name="treatment_id" id="treatment_id" <?= $missingTreatment ? 'required aria-describedby="treatment-review"' : '' ?>
                        <?php $search('treatments', 'treatmentPick') ?>>
                    <option value=""><?= esc($tr('chooseTreatment')) ?></option>
                    <?php if ($treatmentOption): ?>
                        <option selected value="<?= (int) $treatmentOption['id'] ?>"><?= esc($treatmentOption['text']) ?></option>
                    <?php endif ?>
                </select>
                <?php if ($missingTreatment): ?>
                    <div id="treatment-review" class="usage-warning">
                        <p><?= esc($tr('usageTreatmentChanged')) ?></p>
                        <button type="button" class="button secondary" data-unlink-treatment><?= esc($tr('usageUnlink')) ?></button>
                    </div>
                <?php endif ?>
            </div>
            <div class="form-field form-field--wide">
                <label for="usage-notes"><?= esc($tr('notes')) ?></label>
                <textarea id="usage-notes" name="notes" rows="2" maxlength="500"><?= esc($draft['notes'] ?? '') ?></textarea>
            </div>
        </div>
    </section>
    <footer class="form-actions task-actions">
        <button class="button primary" type="submit"><?= esc($tr('recordUsage')) ?></button>
        <a class="button secondary" href="<?= esc(base_url($inventoryReturn), 'attr') ?>" data-form-cancel><?= esc(lang('Studio.cancel')) ?></a>
    </footer>
</form>
<?= view('components/form_discard_dialog', ['studioIcon' => $studioIcon]) ?>
<script type="application/json" id="usage-form-config"><?= json_encode([
    'symbol' => settings()->getCurrencySymbol(),
    'position' => settings()->get('currency_position', 'before'),
    'itemBase' => base_url('inventory/'),
    'insufficient' => $tr('usageCumulative'),
    'invalid' => $tr('usageQuantityHint'),
    'invalidPrice' => $tr('usagePriceInvalid'),
    'excessive' => $tr('usageCostLimit'),
    'remove' => $tr('removeItem'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php foreach (['studio-patient-picker', 'studio-inventory-usage', 'studio-forms'] as $asset): ?>
    <script src="<?= base_url("assets/js/$asset.js") ?>?v=<?= esc(asset_version("assets/js/$asset.js")) ?>" defer></script>
<?php endforeach ?>
<?= $this->endSection() ?>
