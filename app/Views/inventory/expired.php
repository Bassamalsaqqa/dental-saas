<?php
helper(['asset', 'navigation']);
$tr = static fn(string $key) => lang('Inventory.'.$key);
$target = static fn(string $view, int $number) => 'inventory/expired?'.http_build_query([
    'scope'=>$view, 'search'=>$search, 'size'=>$size, 'page'=>$number,
], '', '&', PHP_QUERY_RFC3986);
$returnTo = $target($scope, $page);
$selectedPageSize = $size;
$historyDates = ['expiry_date'=>'itemExpiry', 'batch_expiry'=>'batchExpiry', 'review_expiry'=>'batchReviewDate', 'depleted_expiry'=>'depletedBatchExpiry'];
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row registration-heading"><h1><?= esc($tr($titles[$scope])) ?></h1><nav class="records-actions"><a class="button secondary" href="<?= base_url('inventory') ?>"><?= esc($tr('backToInventory')) ?></a></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<section class="records-note">
    <nav class="records-actions" aria-label="<?= esc($tr('expiryAlerts'), 'attr') ?>">
        <?php foreach ($titles as $view=>$label): ?>
            <a class="button <?= $view === $scope ? 'primary' : 'secondary' ?>" <?= $view === $scope ? 'aria-current="page"' : '' ?>
               href="<?= esc(base_url($view === $scope ? $returnTo : $target($view, 1)), 'attr') ?>"><?= esc($tr($label)) ?></a>
        <?php endforeach ?>
    </nav>
    <p><?= esc($tr('expiryCutoff')) ?> <bdi><?= esc(formatDate($clinicToday)) ?></bdi></p>
    <p><?= esc($tr($titles[$scope].'Subtitle')) ?></p>
</section>
<section class="form-section records-surface">
<form class="records-controls" method="get" action="<?= base_url('inventory/expired') ?>" role="search">
    <input type="hidden" name="scope" value="<?= esc($scope, 'attr') ?>">
    <div class="form-field records-search">
        <label for="records-search"><?= esc(lang('Studio.searchDirectory')) ?></label>
        <input type="search" name="search" value="<?= esc($search, 'attr') ?>" id="records-search" autocomplete="off">
    </div>
    <div class="form-field">
        <label for="records-size"><?= esc(lang('Studio.pageSize')) ?></label>
        <select id="records-size" name="size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select>
    </div>
    <button class="button primary" type="submit"><?= esc($tr('apply')) ?></button>
    <?php if ($search !== ''): ?>
        <a class="button secondary" href="<?= esc(base_url('inventory/expired?scope='.$scope.'&size='.$size), 'attr') ?>"><?= esc($tr('clear')) ?></a>
    <?php endif ?>
    <button class="button secondary" type="button" data-records-print <?= $items ? '' : 'disabled' ?>><?= esc($tr('printExpiryPage')) ?></button>
</form>
<?php if ($items): ?>
<div class="records-table-scroll" role="region" tabindex="0" aria-label="<?= esc($tr($titles[$scope]), 'attr') ?>">
<table data-stack-records data-grid-widths="21,22,13,10,8,8,10,8" class="studio-grid directory-table records-nav-table" aria-label="<?= esc($tr($titles[$scope]), 'attr') ?>">
<thead><tr><?php foreach (['item','expiryDate','recordedStock','category','minimum','unitPrice','supplier','actions'] as $label): ?><th scope="col"><?= esc($tr($label)) ?></th><?php endforeach ?></tr></thead>
<tbody>
<?php foreach ($items as $row):
    $href = workflow_context_url('inventory/'.(int)$row['id'], $returnTo); ?>
    <tr>
        <td><a data-record-link href="<?= esc($href, 'attr') ?>"><strong><?= esc($row['item_name']) ?></strong></a>
            <?php if ($scope === 'history'): ?><small><?= esc($tr($row['status'] ? 'status'.ucfirst($row['status']) : 'unknown')) ?></small><?php endif ?>
            <?php if (!empty($row['description'])): ?><small><?= esc($row['description']) ?></small><?php endif ?>
        </td>
        <td>
            <?php foreach ($row['alerts'] ?? $historyDates as $field=>$label):
                if (empty($row[$field]) || $row[$field] >= $clinicToday) continue; ?>
                <div><?= esc($tr($label)) ?> · <bdi><?= esc(formatDate($row[$field])) ?></bdi></div>
            <?php endforeach ?>
        </td>
        <td><?= (int)$row['quantity'] ?> <?= esc($tr('unit'.ucfirst($row['unit'] ?? 'pieces'))) ?></td>
        <td><?= esc($tr('category'.ucfirst($row['category']))) ?></td>
        <td><?= (int)$row['min_quantity'] ?></td>
        <td><?= esc(formatCurrency($row['unit_price'])) ?></td>
        <td><?= esc($row['supplier'] ?? '—') ?></td>
        <td><a class="button secondary" aria-label="<?= esc($tr('viewDetails').' · '.$row['item_name'], 'attr') ?>" href="<?= esc($href, 'attr') ?>"><?= esc($tr('viewDetails')) ?></a></td>
    </tr>
<?php endforeach ?>
</tbody></table></div>
<footer class="directory-table-footer">
    <p><?= esc(lang($search !== '' ? 'Studio.stockFilteredCount' : 'Studio.stockListCount', [
        'from'=>($page - 1) * $size + 1, 'to'=>min($page * $size, $total), 'total'=>$total,
    ])) ?></p>
    <div class="records-actions">
        <?php foreach ([-1=>'previous', 1=>'next'] as $step=>$label):
            if ($page + $step < 1 || $page + $step > $pages) continue; ?>
            <a class="button secondary" rel="<?= $step < 0 ? 'prev' : 'next' ?>"
               href="<?= esc(base_url($target($scope, $page + $step)), 'attr') ?>"><?= esc(lang('Studio.'.$label)) ?></a>
        <?php endforeach ?>
    </div>
</footer>
<?php else: ?>
    <p role="status"><?= esc($tr($search !== '' ? 'zeroRecords' : 'emptyTable')) ?></p>
<?php endif ?>
</section>
<script id="records-config" type="application/json">{}</script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-records.js') ?>?v=<?= esc(asset_version('assets/js/studio-records.js')) ?>" defer></script><?= $this->endSection() ?>
