<?php
use App\Services\PlatformInvoiceOverview;
use App\Libraries\PlatformPage;

helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$cl = static fn(string $key) => esc(lang('Studio.pc' . $key));
$bill = static fn(string $key) => esc(lang('Studio.platform' . $key));
$selectedClinic = (int) ($filters['clinic_id'] ?? 0);
$createUrl = base_url('controlplane/invoices/create' . ($selectedClinic ? '?clinic_id=' . $selectedClinic : ''));
$clinicNames = array_column($clinics, 'name', 'id');
$filtered = !empty($filters) || $billingError;
$scope = [
    $selectedClinic ? ($clinicNames[$selectedClinic] ?? '') . ' #' . $selectedClinic : lang('Studio.platformAllClinics'),
    isset($filters['status']) ? lang('Studio.platformInvoiceStatus_' . $filters['status']) : lang('Studio.all'),
];
foreach (['from'=>'IssuedFrom', 'to'=>'IssuedTo'] as $field=>$label) {
    if (isset($filters[$field])) $scope[] = lang('Studio.platform' . $label) . ' ' . $filters[$field];
}
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<?php foreach (['forms','platform-billing','create-dialog'] as $sheet):
    $src = 'assets/css/studio-' . $sheet . '.css'; ?>
    <link rel="stylesheet" href="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1><?= esc(lang('UI.cpInvoices')) ?></h1>
    <a class="button primary" data-native-create="platform-invoice-create-dialog" href="<?= $createUrl ?>">
        <?= $studioIcon('plus') ?> <?= $bill('InvoiceCreate') ?>
    </a>
</header>
<?php if (session('error') && old('source_modal') !== 'studio_platform_invoice_create'): ?>
    <p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p>
<?php endif ?>
<section class="form-section">
    <form method="get" action="<?= base_url('controlplane/invoices') ?>" class="platform-invoice-filters">
        <div class="form-field">
            <label for="billing-clinic"><?= $bill('Clinic') ?></label>
            <?= view('control_plane/partials/directory_select', [
                'choices'=>$clinics, 'fieldId'=>'billing-clinic', 'fieldName'=>'clinic_id', 'selectedId'=>$selectedClinic,
                'pickerLabel'=>'Studio.platformClinicPicker', 'emptyLabel'=>lang('Studio.platformAllClinics'), 'required'=>false,
            ]) ?>
        </div>
        <div class="form-field">
            <label for="billing-status"><?= esc(lang('Studio.status')) ?></label>
            <select id="billing-status" name="status">
                <option value=""><?= esc(lang('Studio.all')) ?></option>
                <?php foreach (['draft','sent','paid','overdue','void','cancelled'] as $status): ?>
                    <option value="<?= $status ?>" <?= ($filters['status'] ?? '') === $status ? 'selected' : '' ?>>
                        <?= $bill('InvoiceStatus_' . $status) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <?php foreach (['from'=>'IssuedFrom', 'to'=>'IssuedTo'] as $field=>$label): ?>
            <div class="form-field">
                <label for="billing-<?= $field ?>"><?= $bill($label) ?></label>
                <input type="date" name="<?= $field ?>" id="billing-<?= $field ?>" value="<?= esc($filters[$field] ?? '', 'attr') ?>">
            </div>
        <?php endforeach ?>
        <button class="button primary" type="submit"><?= esc(lang('Studio.filter')) ?></button>
        <?php if ($filtered): ?>
            <a class="button secondary" href="<?= base_url('controlplane/invoices') ?>"><?= esc(lang('Studio.reset')) ?></a>
        <?php endif ?>
    </form>
    <?php if ($billingError): ?>
        <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($billingError) ?></p>
    <?php else: ?>
        <div class="platform-billing-tools">
            <div>
                <h2><?= $bill('InvoiceCount') ?> · <?= count($invoices) ?></h2>
                <p><?php foreach ($scope as $i=>$part): ?><?= $i ? ' · ' : '' ?><bdi><?= esc($part) ?></bdi><?php endforeach ?></p>
            </div>
            <?php if ($invoices): ?>
                <nav>
                    <button class="button secondary" type="button" data-billing-export><?= $bill('ExportLoaded') ?></button>
                    <button class="button secondary" type="button" data-billing-print><?= $bill('PrintLoaded') ?></button>
                </nav>
            <?php endif ?>
        </div>
        <?php if (!$invoices): ?>
            <p class="platform-billing-empty"><?= esc(lang('Studio.emptyList')) ?></p>
        <?php else: ?>
            <table class="studio-grid" id="platform-invoices" data-stack-records data-grid-widths="15,17,10,10,12,12,12,12" aria-label="<?= esc(lang('UI.cpInvoices'), 'attr') ?>">
                <thead>
                <tr>
                    <?php foreach (['InvoiceNumber','Clinic','IssueDate','DueDate','InvoiceTotal'] as $key): ?>
                        <th scope="col"><?= $bill($key) ?></th>
                    <?php endforeach ?>
                    <th scope="col"><?= $cl('InvoiceRecorded') ?></th>
                    <th scope="col"><?= $cl('InvoiceRemaining') ?></th>
                    <th scope="col"><?= esc(lang('Studio.status')) ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($invoices as $invoice):
                    $url = PlatformPage::path('invoices/' . (int) $invoice['id'], $filters);
                    $status = $invoice['status'];
                    $unit = $invoice['display_currency'];
                    $balance = $invoice['position'];
                ?>
                    <tr data-billing-record>
                        <td>
                            <a href="<?= esc(base_url($url), 'attr') ?>"><bdi><?= esc($invoice['invoice_number']) ?></bdi></a>
                        </td>
                        <td>
                            <span><bdi><?= esc($invoice['clinic_name'] ?? '') ?></bdi> <bdi dir="ltr">#<?= (int) $invoice['clinic_id'] ?></bdi></span>
                            <?php if (!empty($invoice['clinic_domain'])): ?><small dir="ltr"><?= esc($invoice['clinic_domain']) ?></small><?php endif ?>
                        </td>
                        <td><bdi dir="ltr"><?= esc($invoice['issue_date']) ?></bdi></td>
                        <td><bdi dir="ltr"><?= esc($invoice['due_date']) ?></bdi></td>
                        <td>
                            <strong><bdi dir="ltr"><?= $unit === 'UNKNOWN' ? '' : esc($unit) . ' ' ?><?= PlatformInvoiceOverview::amount($invoice['total_cents']) ?></bdi></strong>
                            <?php if ($unit === 'UNKNOWN'): ?><?= $cl('UnknownCurrency') ?><?php endif ?>
                        </td>
                        <?php require __DIR__ . '/partials/balances.php' ?>
                        <td>
                            <?php if ($balance['partial']): ?><strong><?= $cl('InvoicePartial') ?></strong><?php endif ?>
                            <?php if ($balance['review']): ?><strong><?= $cl('InvoiceReview') ?></strong><?php endif ?>
                            <span class="platform-billing-status" data-status="<?= esc($status, 'attr') ?>"><?= $bill('InvoiceStatus_' . $status) ?></span>
                        </td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
            <section class="platform-billing-summary">
                <h3 class="section-heading"><?= $cl('BillingProjection') ?></h3>
                <p><?= $bill('InvoiceScopeHelp') ?></p>
                <?php require __DIR__ . '/partials/totals.php' ?>
            </section>
        <?php endif ?>
    <?php endif ?>
</section>
<?= view('components/studio_native_create_dialog', [
    'studioIcon'=>$studioIcon, 'createId'=>'platform-invoice-create-dialog', 'createFormId'=>'invoiceForm',
    'createTitle'=>lang('Studio.platformInvoiceCreate'), 'createAction'=>base_url('controlplane/invoices'),
    'createSource'=>'studio_platform_invoice_create', 'createReturn'=>'controlplane/invoices',
    'createFields'=>'control_plane/invoices/partials/studio_compose_fields',
    'createData'=>['clinics'=>$clinics,'studioIcon'=>$studioIcon, 'invoiceKey'=>$invoiceKey, 'composeDialog'=>true, 'selectedClinic'=>$selectedClinic],
    'createFullPage'=>$createUrl, 'createSubmit'=>lang('Studio.platformInvoiceCreate'),
]) ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php foreach (['studio-patient-picker', 'studio-platform-invoice', 'studio-platform-billing'] as $script):
    $src = 'assets/js/' . $script . '.js'; ?>
    <script src="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>" defer></script>
<?php endforeach ?>
<?= $this->endSection() ?>
