<?php if (!empty($invoiceStats['unknown_currency'])): ?>
<p class="form-notice">
<?= $cl('UnclassifiedInvoices') ?> · <bdi><?= (int) $invoiceStats['unknown_currency'] ?></bdi>
</p>
<?php endif; ?>
<?php if (!empty($invoiceStats['review'])): ?>
    <p class="form-notice"><?= $cl('InvoiceReviewCount') ?> · <bdi><?= (int) $invoiceStats['review'] ?></bdi></p>
<?php endif ?>
<dl class="clinic-subscription-facts platform-invoice-metrics">
<?php if (!empty($invoiceStats['remaining'])): ?>
    <div>
        <dt><?= $cl('RemainingInvoices') ?></dt>
        <?php foreach ($invoiceStats['remaining'] as $unit=>$cents): ?>
            <dd><bdi dir="ltr"><?= esc($unit) ?> <?= esc(\App\Services\PlatformInvoiceOverview::amount($cents)) ?></bdi></dd>
        <?php endforeach ?>
    </div>
<?php endif ?>
<?php foreach (['outstanding' => 'Outstanding', 'revenue_month' => 'MonthPaid'] as $metric => $label): ?>
<div>
<dt><?= $cl($label) ?></dt>
<?php foreach ($invoiceStats['by_currency'] as $unit => $totals): ?>
<dd><bdi dir="ltr"><?= esc($unit) ?> <?= esc(\App\Services\PlatformInvoiceOverview::amount($totals[$metric])) ?></bdi></dd>
<?php endforeach; ?>
<?php if (!$invoiceStats['by_currency']): ?>
<dd>—</dd>
<?php endif; ?>
</div>
<?php endforeach; ?>
<div>
<dt><?= $cl('Overdue') ?></dt>
<dd><?= (int) $invoiceStats['overdue'] ?></dd>
</div>
</dl>
