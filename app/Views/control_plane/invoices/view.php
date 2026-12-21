<?php
use App\Libraries\PlatformPage;
use App\Services\PlatformInvoiceInput;
use App\Services\PlatformInvoiceOverview as Overview;

helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$bill = static fn(string $key) => esc(lang('Studio.platform' . $key));
$cl = static fn(string $key) => esc(lang('Studio.pc' . $key));
$unit = $position['unit'];
$money = static fn(?int $cents) => $cents === null ? '—'
    : ($unit === 'UNKNOWN' ? $cl('UnknownCurrency') : esc($unit)) . ' ' . Overview::amount($cents);
$id = (int) $invoice['id'];
$clinicName = $clinic['name'] ?? lang('Studio.platformClinic');
$action = static fn(string $route) => esc(base_url(PlatformPage::path('invoices/' . $id . '/' . $route, $filters)), 'attr');
$items = json_decode($invoice['items_json'] ?? '', true);
$items = is_array($items) ? array_filter($items, 'is_array') : [];
$problem = session('error');
// A later payment can settle the invoice before the first receipt's redirect is opened.
$confirmation = $receiptResult['result'] ?? null;
if ($confirmation === 'PartRecorded' && !$position['partial']) {
    $confirmation = $position['due'] === 0 ? 'PartRecordedNowPaid' : 'PartRecordedOnly';
}
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<?php foreach (['forms', 'platform-billing'] as $sheet):
    $src = 'assets/css/studio-' . $sheet . '.css'; ?>
    <link rel="stylesheet" href="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1><?= $bill('SubscriptionBilling') ?></h1>
    <nav class="platform-billing-actions">
        <a class="button secondary" href="<?= esc(base_url(PlatformPage::path('invoices', $filters)), 'attr') ?>">
            <?= esc(lang('UI.cpInvoices')) ?>
        </a>
        <button class="button secondary" type="button" data-billing-print><?= $bill('PrintDocument') ?></button>
    </nav>
</header>
<div class="platform-invoice-detail">
    <section class="form-section platform-invoice-identity-card">
        <header class="platform-billing-section-heading">
            <div>
                <h2><bdi><?= esc($clinicName) ?></bdi> <bdi dir="ltr">#<?= (int) $invoice['clinic_id'] ?></bdi></h2>
                <p><?= $bill('InvoiceNumber') ?> <bdi dir="ltr"><?= esc($invoice['invoice_number']) ?></bdi></p>
            </div>
            <span class="platform-billing-status" data-status="<?= esc($invoice['status'], 'attr') ?>">
                <?= $position['partial'] ? $cl('InvoicePartial') . ' · ' : '' ?><?= $bill('InvoiceStatus_' . $invoice['status']) ?>
            </span>
        </header>
        <dl class="platform-invoice-metrics" aria-label="<?= $bill('IssueTotals') ?>">
            <?php foreach (['total'=>$bill('InvoiceTotal'), 'paid'=>$cl('InvoiceRecorded'), 'due'=>$cl('InvoiceRemaining')] as $key=>$title): ?>
                <div>
                    <dt><?= $title ?></dt>
                    <dd><bdi dir="ltr"><?= $money($key !== 'total' && $position['review'] ? null : $position[$key]) ?></bdi></dd>
                </div>
            <?php endforeach ?>
        </dl>
        <?php if ($position['review']): ?>
            <p class="platform-billing-warning"><?= $bill('CheckHistory') ?></p>
        <?php endif ?>
        <nav class="platform-billing-quick">
            <?php if ($position['payable']): ?>
                <a class="button primary" href="#payment-amount"><?= $bill('RecordPayment') ?></a>
            <?php endif ?>
            <a class="button secondary" href="#invoice-payments"><?= $bill('PaymentHistory') ?> · <?= count($payments) ?></a>
        </nav>
    </section>
    <?php if ($position['payable']): ?>
        <?php require __DIR__ . '/partials/payment.php' ?>
    <?php endif ?>
    <div class="platform-invoice-document">
        <section class="form-section" id="invoice-payments" tabindex="-1">
            <h2><?= $bill('PaymentHistory') ?></h2>
            <?php if ($problem): ?>
                <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($problem) ?></p>
            <?php endif ?>
            <?php if (!$payments): ?>
                <p class="platform-billing-empty"><?= $bill('NoPayments') ?></p>
            <?php else: ?>
                <ol class="platform-payment-list">
                    <?php foreach ($payments as $payment):
                        $method = $payment['payment_method'] ?? 'manual';
                        $methodText = isset(PlatformInvoiceInput::METHODS[$method])
                            ? lang('Finance.' . PlatformInvoiceInput::METHODS[$method])
                            : ($method === 'manual' ? lang('Studio.platformManualPayment') : $method);
                    ?>
                        <li id="platform-payment-<?= (int) $payment['id'] ?>" tabindex="-1">
                            <?php if ((int) ($receiptResult['payment_id'] ?? 0) === (int) $payment['id']): ?>
                                <p role="status" class="platform-receipt-confirmation"><?= $bill($confirmation) ?></p>
                            <?php endif ?>
                            <p class="platform-payment-context">
                                <bdi><?= esc($clinicName) ?></bdi> · <bdi dir="ltr"><?= esc($invoice['invoice_number']) ?></bdi>
                            </p>
                            <div>
                                <strong><bdi dir="ltr"><?= $money(Overview::cents($payment['amount'])) ?></bdi></strong>
                                <bdi><?= esc($methodText) ?></bdi> · <?= $bill('Payment_' . $payment['status']) ?>
                            </div>
                            <div>
                                <bdi dir="ltr">#<?= (int) $payment['id'] ?></bdi>
                                <time dir="ltr"><?= esc($payment['paid_at'] ?: '—') ?></time>
                            </div>
                            <?php if ((string) $payment['transaction_reference'] !== ''): ?>
                                <p><?= $bill('PaymentReference') ?> <bdi><?= esc($payment['transaction_reference']) ?></bdi></p>
                            <?php endif ?>
                            <?php if ($position['due'] !== null): ?>
                                <p class="platform-payment-context">
                                    <?= $bill('BalanceNow') ?> <bdi dir="ltr"><?= $money($position['due']) ?></bdi>
                                </p>
                            <?php endif ?>
                            <?php if ((string) $payment['notes'] !== ''): ?>
                                <details class="platform-billing-private">
                                    <summary><?= esc(lang('Finance.notes')) ?></summary>
                                    <p dir="auto"><?= esc($payment['notes']) ?></p>
                                </details>
                            <?php endif ?>
                        </li>
                    <?php endforeach ?>
                </ol>
            <?php endif ?>
        </section>
        <section class="form-section">
            <h2><?= $bill('InvoiceItems') ?></h2>
            <dl class="platform-invoice-facts">
                <?php foreach (['issue_date'=>'IssueDate', 'due_date'=>'DueDate', 'paid_at'=>'PaidAt'] as $field=>$label): ?>
                    <?php if (!empty($invoice[$field])): ?>
                        <div><dt><?= $bill($label) ?></dt><dd><bdi dir="ltr"><?= esc($invoice[$field]) ?></bdi></dd></div>
                    <?php endif ?>
                <?php endforeach ?>
            </dl>
            <?php if ($items): ?>
                <table class="studio-grid platform-document-table" data-stack-records data-grid-widths="40,14,22,24"
                       aria-label="<?= $bill('InvoiceItems') ?>">
                    <thead><tr>
                        <?php foreach (['ItemDescription','Quantity','UnitPrice','InvoiceTotal'] as $key): ?>
                            <th scope="col"><?= $bill($key) ?></th>
                        <?php endforeach ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($items as $item):
                        $price = $item['unit_price'] ?? null;
                        $qty = $item['quantity'] ?? null;
                        $cents = is_numeric($price) ? Overview::cents((string) $price) : null;
                    ?>
                        <tr>
                            <td><bdi><?= is_scalar($item['description'] ?? null) ? esc($item['description']) : '—' ?></bdi></td>
                            <td><bdi dir="ltr"><?= is_numeric($qty) ? esc((string) $qty) : '—' ?></bdi></td>
                            <td><bdi dir="ltr"><?= $money($cents) ?></bdi></td>
                            <td><bdi dir="ltr"><?= $money(Overview::lineAmount($qty, $cents)) ?></bdi></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="platform-billing-warning"><?= $bill('EntryUnavailable') ?></p>
            <?php endif ?>
            <dl class="platform-invoice-totals">
                <?php foreach (['subtotal'=>'Subtotal','tax_amount'=>'TaxAmount','total_amount'=>'InvoiceTotal'] as $field=>$label): ?>
                    <div>
                        <dt><?= $bill($label) ?>
                            <?php if ($field === 'tax_amount'): ?><bdi dir="ltr"><?= esc($invoice['tax_percentage']) ?>%</bdi><?php endif ?>
                        </dt>
                        <dd><bdi dir="ltr"><?= $money(Overview::cents($invoice[$field])) ?></bdi></dd>
                    </div>
                <?php endforeach ?>
            </dl>
            <?php if ((string) $invoice['notes'] !== ''): ?>
                <div class="platform-document-notes">
                    <h3><?= $bill('PublicNotes') ?></h3>
                    <p dir="auto"><?= esc($invoice['notes']) ?></p>
                </div>
            <?php endif ?>
        </section>
    </div>
    <aside class="platform-invoice-sidebar">
        <?php if ((string) $invoice['private_notes'] !== ''): ?>
            <section class="form-section platform-billing-private">
                <h2><?= $bill('PrivateNotes') ?></h2>
                <p dir="auto"><?= esc($invoice['private_notes']) ?></p>
            </section>
        <?php endif ?>
        <details class="form-section">
            <summary><?= $bill('InvoiceActions') ?></summary>
            <form method="post" action="<?= $action('email') ?>">
                <?= csrf_field() ?>
                <button class="button secondary" type="submit" data-billing-review="email"><?= $bill('LogEmailAction') ?></button>
            </form>
            <p class="platform-billing-explanation"><?= $bill('EmailNotSending') ?></p>
            <?php if ($position['deletable']): ?>
                <form method="post" id="invoice-delete" action="<?= $action('delete') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="invoice_review" value="<?= esc($review, 'attr') ?>">
                    <button class="button destructive" type="submit" data-billing-review="delete"><?= $bill('DeleteInvoice') ?></button>
                </form>
            <?php else: ?>
                <p class="platform-billing-explanation"><?= $bill('InvoiceDeleteRestricted') ?></p>
            <?php endif ?>
        </details>
    </aside>
</div>
<?php require __DIR__ . '/partials/confirm.php' ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-platform-billing.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform-billing.js')) ?>" defer></script>
<?= $this->endSection() ?>
