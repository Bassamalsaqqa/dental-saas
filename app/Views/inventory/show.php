<?php
helper('asset');include APPPATH.'Views/inventory/partials/movement_labels.php';include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';
$tr=static fn(string $key)=>lang('Inventory.'.$key);$canEdit=$v4Can('inventory','edit');$canDelete=$v4Can('inventory','delete');$id=(int)$item['id'];
$stockLabel=$tr((int)$item['quantity']<=0?'outOfStockStatus':((int)$item['quantity']<=(int)$item['min_quantity']?'lowStockStatus':'inStockStatus'));
$unallocated = (int) ($batches[0]['unallocated_qty'] ?? $item['quantity']);
$display=static fn($v)=>esc($v===null||$v===''?'—':(string)$v);
$backLabel = match (strtok($return_to ?? '', '?')) {
    'inventory/low-stock' => 'backToLowStock',
    'inventory/movements' => 'backToMovements',
    'inventory/reorder-list' => 'backToReorder',
    'inventory/expired' => 'backToExpiry',
    default => 'backToInventory',
};
$mappingDraft = $mappingRetry['draft'] ?? [];
$correctMapping = isset($mappingRetry) && !isset($mappingRetry['reviewMessage']);
$missingSupplier = $correctMapping && !empty($mappingRetry['missingSupplier']);
$mappingTerms = [];
if ($canEdit) {
    foreach ($supplier_links ?? [] as $link) {
        $mappingTerms[(int) $link['supplier_id']] = [
            'supplier_sku'=>$link['supplier_sku'] ?? '', 'pack_size_label'=>$link['pack_size_label'] ?? '',
            'preferred_order_qty'=>$link['preferred_order_qty'] ?? '', 'last_unit_price'=>$link['last_unit_price'] ?? '',
            'link_currency'=>$link['currency'] ?? 'ILS', 'is_preferred'=>(bool) $link['is_preferred'],
            'link_notes'=>$link['notes'] ?? '',
        ];
    }
}
$fieldPrefix='detail';
$field=static function(string $name,string $label,string $type='text',string $attrs='',string $value='')use(&$fieldPrefix, $mappingDraft){
    if ($fieldPrefix === 'stock-mapping') $value = $mappingDraft[$name] ?? $value;
?>
<div class="form-field"><label for="<?= esc($fieldPrefix) ?>-<?= esc($name,'attr') ?>"><?= esc($label) ?></label><input id="<?= esc($fieldPrefix) ?>-<?= esc($name,'attr') ?>" name="<?= esc($name,'attr') ?>" type="<?= esc($type,'attr') ?>" value="<?= esc($value,'attr') ?>" <?= $attrs ?>></div>
<?php };
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-item-detail.css') ?>?v=<?= esc(asset_version('assets/css/studio-item-detail.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="record-workspace item-workspace"><header class="record-heading"><div><h1><?= esc($item['item_name']) ?></h1><p><?= esc($stockLabel) ?></p></div><div class="detail-actions"><a class="button secondary" href="<?= esc(workflow_back('inventory',$return_to??null),'attr') ?>"><?= esc($tr($backLabel)) ?></a><?php if($canEdit): ?><a class="button primary" href="<?= esc(workflow_context_url('inventory/'.$id.'/edit',$return_to??'inventory/'.$id),'attr') ?>"><?= esc($tr('edit')) ?></a><?php endif; ?></div></header>
<?php foreach(['error'] as $flash):if(session($flash)): ?><p role="<?= $flash==='error'?'alert':'status' ?>" class="form-notice <?= $flash==='error'?'form-notice--error':'' ?>"><?= esc(session($flash)) ?></p><?php endif;endforeach; ?>
<?php if (!empty($correctedMovement)):
    $correctedDependency = !empty($correctedSource) ? \App\Services\InventoryCorrection::dependencyType($correctedSource) : null;
    $correctedGuide = !empty($correctedNext) ? \App\Services\InventoryCorrection::guidanceKey($correctedNext) : null; ?>
    <section class="record-panel" id="stock-corrected" tabindex="-1">
        <h2><?= esc(lang('StockCorrection.saved')) ?> <bdi>#<?= (int) $correctedMovement['id'] ?></bdi> · <?= esc(lang('StockCorrection.quantityOnlyBadge')) ?></h2>
        <p><bdi><?= esc($movementReference($correctedMovement)) ?></bdi> · <bdi><?= esc($correctedMovement['notes']) ?></bdi>
            · <bdi dir="ltr"><?= (int) $correctedMovement['quantity_before'] ?> → <?= (int) $correctedMovement['quantity_after'] ?></bdi></p>
        <p><?= esc(lang('StockCorrection.postedCost')) ?>: <bdi><?= isset($correctedMovement['unit_cost']) ? esc(formatCurrency($correctedMovement['unit_cost'])) : '—' ?></bdi>
            · <?= esc($tr('totalCost')) ?> <bdi><?= isset($correctedMovement['total_cost']) ? esc(formatCurrency($correctedMovement['total_cost'])) : '—' ?></bdi></p>
        <p><?= esc(lang('StockCorrection.savedUnchanged')) ?></p>
        <?php if ($correctedGuide !== null && $canEdit): ?>
            <div class="detail-warning" data-correction-next="<?= esc($correctedNext, 'attr') ?>">
                <h3><?= esc(lang('StockCorrection.nextStepTitle')) ?></h3>
                <p><?= esc(lang('StockCorrection.'.$correctedGuide)) ?></p>
                <div class="detail-actions">
                    <?php if ($correctedNext === 'unit'): ?>
                        <a class="button primary" href="<?= esc(workflow_context_url('inventory/'.$id.'/edit', $return_to ?? 'inventory/'.$id), 'attr') ?>"><?= esc(lang('StockCorrection.reviewItemUnit')) ?></a>
                    <?php else: ?>
                        <button type="button" class="button primary" data-dialog="stock-receive"><?= esc(lang('StockCorrection.reenterReceipt')) ?></button>
                    <?php endif ?>
                </div>
            </div>
        <?php endif ?>
        <?php if ($correctedDependency === 'receipt'): ?>
            <div data-correction-dependencies>
                <?php if ($v4Can('finance', 'view')): ?>
                    <?php if (!empty($correctedBills)): ?>
                        <p><?= esc(lang('StockCorrection.reviewLinkedBills')) ?></p>
                        <ul class="detail-actions">
                            <?php foreach ($correctedBills as $bill): ?>
                                <li><a class="button secondary" href="<?= esc(site_url('finance/' . (int) $bill['id']), 'attr') ?>"><bdi><?= esc($bill['transaction_id']) ?></bdi></a></li>
                            <?php endforeach ?>
                        </ul>
                    <?php else: ?>
                        <p><?= esc(lang('StockCorrection.noLinkedBills')) ?></p>
                    <?php endif ?>
                <?php else: ?>
                    <p><?= esc(lang('StockCorrection.reviewBillsFinance')) ?></p>
                <?php endif ?>
            </div>
        <?php endif ?>
        <div class="detail-actions">
            <a class="button secondary" href="<?= esc(workflow_context_url('inventory/'.$id.'?movement='.(int) $correctedMovement['reference_id'].'&batch_page='.$batchPage, $return_to ?? null).'#stock-correction','attr') ?>"><?= esc(lang('StockCorrection.original')) ?></a>
            <?php if ($correctedDependency === 'receipt'): ?>
                <a class="button secondary" href="<?= esc(workflow_context_url('inventory/'.$id.'?received='.(int) $correctedMovement['reference_id'], $return_to ?? 'inventory/'.$id).'#stock-received', 'attr') ?>"><?= esc(lang('StockCorrection.reviewReceipt')) ?></a>
            <?php elseif ($correctedDependency === 'usage'): ?>
                <a class="button secondary" href="<?= esc(workflow_context_url('inventory/usage-history', 'inventory/'.$id), 'attr') ?>"><?= esc(lang('StockCorrection.reviewUsage')) ?></a>
            <?php endif ?>
        </div>
    </section>
<?php endif ?>
<?php if (isset($correction)) include APPPATH.'Views/inventory/partials/correction.php'; ?>
<?php if (!empty($received_stock)): ?>
<section class="record-panel" id="stock-received" tabindex="-1">
    <h2><?= esc($tr('stockReceipt')) ?> · <?= (int) $received_stock['quantity_change'] ?> <?= esc(lang('Inventory.unit' . ucfirst($item['unit'] ?? 'pieces'))) ?></h2>
    <?php if (isset($received_stock['total_cost'])): ?>
        <strong><?= esc($tr('totalCost')) ?> <bdi><?= esc(formatCurrency($received_stock['total_cost'])) ?></bdi></strong>
    <?php endif ?>
    <p>
        <bdi><?= esc(formatDateTime($received_stock['created_at'])) ?></bdi>
        · <?= esc(lang('Studio.quantityBefore')) ?> <?= (int) $received_stock['quantity_before'] ?>
        · <?= esc(lang('Studio.quantityAfter')) ?> <?= (int) $received_stock['quantity_after'] ?>
        <?php if (!empty($received_stock['batch_lot_number'])): ?> · <?= esc($tr('lot')) ?> <bdi><?= esc($received_stock['batch_lot_number']) ?></bdi><?php endif ?>
        <?php if (!empty($received_stock['batch_expiry_date'])): ?> · <?= esc($tr('expiry')) ?> <bdi><?= esc(formatDate($received_stock['batch_expiry_date'])) ?></bdi><?php endif ?>
    </p>
    <?php if ($canEdit): ?>
        <a class="button secondary" href="<?= esc(workflow_context_url('inventory/'.$id.'?movement='.(int) $received_stock['id'].'&batch_page='.$batchPage, $return_to ?? null).'#stock-correction','attr') ?>"><?= esc(lang('StockCorrection.correct')) ?></a>
    <?php endif ?>
    <?php if (!empty($receipt_bills) && $v4Can('finance', 'view')): ?>
        <ul class="detail-actions">
            <?php foreach ($receipt_bills as $bill): ?>
                <li><a class="button secondary" href="<?= esc(site_url('finance/' . (int) $bill['id']), 'attr') ?>"><?= esc($tr('openSupplierBill')) ?><?php if (count($receipt_bills) > 1): ?> · <bdi><?= esc($bill['transaction_id']) ?></bdi><?php endif ?></a></li>
            <?php endforeach ?>
        </ul>
    <?php elseif (empty($receipt_bills) && $v4Can('finance', 'create')): ?>
        <p role="status"><?= esc(lang('Finance.receiptBillCreated')) ?></p>
    <?php endif ?>
    <?php if (empty($receipt_bills) && $v4Can('finance', 'create')): ?>
        <a class="button secondary" href="<?= esc(site_url('finance/expenses/create?stock_receipt=' . (int) $received_stock['id']), 'attr') ?>"><?= esc(lang('Finance.receiptBillLink')) ?></a>
    <?php endif ?>
</section>
<?php endif ?>
<p id="stock-feedback" class="form-notice" role="status" hidden></p>
<section class="record-stock-band" aria-label="<?= esc($tr('stockDetails'),'attr') ?>">
    <?php foreach ([
        [$tr('recordedStock'), $item['quantity'] . ' ' . lang('Inventory.unit' . ucfirst($item['unit'] ?? 'pieces'))],
        [$tr('minimum'), $item['min_quantity']],
        [$tr('unitPrice'), formatCurrency($item['unit_price'])],
        ...(!empty($received_stock) ? [] : [[$tr('estimatedValue'), formatCurrency($item['quantity'] * $item['unit_price'])]]),
    ] as [$label, $value]): ?>
        <div>
            <span><?= esc($label) ?></span>
            <strong><bdi><?= $display($value) ?></bdi></strong>
        </div>
    <?php endforeach ?>
</section>
<div class="record-layout record-layout--stock"><section class="record-panel record-identity"><header><h2><?= esc(lang('Studio.itemIdentity')) ?></h2></header><?php if (!empty($item['description'])): ?><p><?= $display($item['description']) ?></p><?php endif ?><dl class="record-summary">
<?php foreach(['category'=>'category','status'=>'status','location'=>'location','supplier'=>'supplier','purchase_date'=>'purchaseDate','expiry_date'=>'itemExpiry','created_at'=>'created','updated_at'=>'lastUpdated'] as $key=>$label):$value=$item[$key]??'';if($value==='')continue;if($key==='category')$value=lang('Inventory.category'.ucfirst($value));if($key==='status')$value=lang('Inventory.status'.ucfirst($value));if(str_ends_with($key,'_date')&&$value)$value=formatDate($value);if(str_ends_with($key,'_at')&&$value)$value=formatDateTime($value); ?>
<div><dt><?= esc($tr($label)) ?></dt><dd><?= $display($value) ?></dd></div><?php endforeach; ?>
<?php $creator=trim(($item['creator_first_name']??'').' '.($item['creator_last_name']??''));if($creator!==''): ?><div><dt><?= esc($tr('actor')) ?></dt><dd><?= esc($creator) ?></dd></div><?php endif; ?></dl>
<?php if(!empty($item['notes'])): ?><h3><?= esc($tr('notes')) ?></h3><p class="detail-preserve-lines"><?= esc($item['notes']) ?></p><?php endif; ?></section>
<section class="record-panel record-operation"><header><h2><?= esc($tr('stockDetails')) ?></h2></header><p><?= esc($stockLabel) ?></p><?php if((int)$item['quantity']<=(int)$item['min_quantity']): ?><p class="detail-warning"><?= esc($tr('lowStockAlert')) ?></p><?php endif; ?>
<?php if ($batches === null): ?>
    <p role="alert" class="detail-warning"><?= esc($tr('batchStockChanged')) ?></p>
<?php else: ?>
    <?php if ($unallocated): ?>
        <p><?= esc($tr('unallocatedQty')) ?> · <strong><?= $unallocated ?> <?= esc($tr('unit'.ucfirst($item['unit'] ?? 'pieces'))) ?></strong></p>
    <?php endif ?>
    <?php foreach ($expiryAlerts as $fieldName=>$label):
        $date = $fieldName === 'expiry_date' ? $item['expiry_date'] : $batches[0][$fieldName];
        $review = in_array($label, ['itemExpiryReview', 'batchReview'], true); ?>
        <p class="<?= $review ? 'detail-warning' : 'record-expired-notice' ?>"><?= esc($tr($fieldName === 'review_expiry' ? 'batchReviewDate' : $label)) ?> · <bdi><?= esc(formatDate($date)) ?></bdi></p>
    <?php endforeach ?>
    <?php if ($batches): ?><a class="button secondary" href="#batches"><?= esc($tr('batchReview')) ?></a><?php endif ?>
<?php endif ?>
<?php if ($canEdit): ?>
<div class="record-operation-actions">
    <?php $inStock = ($item['status'] ?? '') === 'active' && (int) $item['quantity'] > 0; ?>
    <?php if (($item['status'] ?? '') === 'active'): ?>
        <a class="button <?= $inStock ? 'primary' : 'secondary' ?>" href="<?= esc(workflow_context_url('inventory/usage?item_id='.(int) $id,'inventory/'.$id),'attr') ?>"><?= esc($tr('recordUsage')) ?></a>
    <?php endif ?>
    <?php if ($v4Can('finance','create') && $item['status'] === 'active'): ?>
        <a class="button secondary" href="<?= esc(site_url('finance/expenses/create?purchase_item='.$id), 'attr') ?>"><?= esc(lang('Finance.recordPurchase')) ?></a>
    <?php endif ?>
    <button type="button" class="button <?= $inStock ? 'secondary' : 'primary' ?>" id="receive" data-dialog="stock-receive"><?= $studioIcon('box') ?><?= esc($tr('receiveStock')) ?></button>
    <button type="button" class="button secondary" data-dialog="stock-adjust"><?= $studioIcon('plus') ?><?= esc($tr('adjustStock')) ?></button>
    <button type="button" class="button secondary" id="reorder" data-dialog="stock-reorder" aria-haspopup="dialog"><?= $studioIcon('plus') ?><?= esc($tr('addToReorderList')) ?></button>
</div>
<?php endif ?>
<a class="button secondary" href="<?= base_url('inventory/movements?inventory_id='.(int) $id) ?>"><?= esc($tr('itemMovements')) ?></a>
<a class="button secondary" href="<?= esc(workflow_context_url('inventory/usage-history','inventory/'.$id),'attr') ?>"><?= esc(lang('Studio.allClinicUsage')) ?></a>
<?php if($canDelete): ?><button class="button destructive" type="button" id="delete-item" data-dialog="stock-delete"><?= esc($tr('delete')) ?></button><?php endif; ?></section></div>
<section class="record-panel detail-suppliers" id="suppliers"><header class="detail-actions"><h2><?= esc($tr('supplierMappings')) ?></h2><?php if($canEdit): ?><button class="button secondary" type="button" data-dialog="stock-mapping"><?= esc($tr('addUpdateMapping')) ?></button><?php endif; ?></header>
<?php if (isset($mappingRetry['reviewMessage'])): ?>
    <p role="alert" class="form-notice form-notice--error"><?= esc(lang($mappingRetry['reviewMessage'])) ?></p>
<?php endif ?>
<?php if(empty($supplier_links)): ?><p><?= esc($tr('noSupplierMappings')) ?></p><?php endif; ?>
<div class="detail-supplier-grid"><?php foreach($supplier_links??[] as $link): ?><article><h3><a href="<?= base_url('inventory/suppliers/'.(int)$link['supplier_id']) ?>"><?= $display($link['supplier_name']??'') ?></a></h3><?php if(!empty($link['is_preferred'])): ?><span class="detail-tag"><?= esc($tr('preferred')) ?></span><?php endif; ?><dl class="record-summary">
<?php foreach(['supplier_sku'=>'supplierSku','pack_size_label'=>'packSize','preferred_order_qty'=>'preferredQty'] as $key=>$label): ?><div><dt><?= esc($tr($label)) ?></dt><dd><?= $display($link[$key]??'') ?></dd></div><?php endforeach; ?>
<div><dt><?= esc($tr('lastPrice')) ?></dt><dd><?= isset($link['last_unit_price'])?esc(($link['currency']??'ILS').' '.number_format((float)$link['last_unit_price'],2)):'—' ?></dd></div></dl><?php if(!empty($link['notes'])): ?><p><?= esc($link['notes']) ?></p><?php endif; ?>
<?php if($canEdit): ?><div class="detail-actions"><form method="post" action="<?= base_url('inventory/'.$id.'/supplier-link/'.(int)$link['id'].'/delete') ?>" data-confirm-mapping><?= csrf_field() ?><?= view('components/studio_context') ?><input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>"><?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?><button class="button destructive" type="submit"><?= esc($tr('removeItem')) ?></button></form></div><?php endif; ?></article><?php endforeach; ?></div></section>
<?php
$tables=[['movementsTitle',$movements??[],['created_at'=>'date','movement_type'=>'movementType','quantity_change'=>'change','quantity_before'=>'Studio.quantityBefore','quantity_after'=>'Studio.quantityAfter','unit_cost'=>'cost','reference'=>'reference','actor'=>'actor']],['batchesLotsFoundation',$batches??[],['lot_number'=>'lot','expiry_date'=>'expiry','received_qty'=>'receivedQty','balance_qty'=>'remainingQty','unit_cost'=>'cost','created_at'=>'created']]];
foreach($tables as [$title,$records,$columns]): ?>
<section class="record-panel detail-records"<?= $title === 'batchesLotsFoundation' ? ' id="batches"' : '' ?>><header><h2><?= esc($tr($title)) ?></h2></header>
<?php if ($title === 'batchesLotsFoundation' && $records && $unallocated): ?>
    <p class="detail-warning"><?= esc($tr('batchesLotsFoundationHelp')) ?></p>
<?php endif ?>
<?php if ($title === 'batchesLotsFoundation' && $batches === null): ?><p><?= esc($tr('batchStockChanged')) ?></p>
<?php elseif(!$records): ?><p><?= esc($tr($title==='movementsTitle'?'noStockMovementsYet':'noBatchesYet')) ?></p><?php else: ?><div class="detail-table-wrap" role="region" aria-label="<?= esc($tr($title), 'attr') ?>" tabindex="0"><table data-stack-records class="studio-grid" data-grid-widths="<?= $title === 'movementsTitle' ? '16,15,9,10,10,12,17,11' : '20,17,14,15,15,19' ?>"><thead><tr><?php foreach($columns as $label): ?><th scope="col"><?= esc(str_contains($label,'.')?lang($label):$tr($label)) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach($records as $record): ?><tr><?php foreach($columns as $key=>$label):$value=$record[$key]??'';if($key==='created_at'&&$value)$value=formatDateTime($value);if ($key === 'balance_qty' && $value === '') $value = $tr('unknownBalance');
if ($key === 'expiry_date') $value = $value ? formatDate($value) : lang('Studio.stockNoExpiry');
if($key==='movement_type')$value=$movementLabel($value);if($key==='quantity_change'&&(int)$value>0)$value='+'.$value;if($key==='unit_cost'&&$value!==null&&$value!=='')$value=$title==='batchesLotsFoundation'?($record['currency']??'ILS').' '.number_format((float)$value,2):formatCurrency($value);if($key==='reference')$value=$movementReference($record);if($key==='actor')$value=trim(($record['actor_first_name']??'').' '.($record['actor_last_name']??'')); ?>
<td data-label="<?= esc(str_contains($label,'.')?lang($label):$tr($label),'attr') ?>"><?php if ($key === 'reference' && $isStockReceipt($record)): ?><a href="<?= esc(workflow_context_url('inventory/'.$id.'?received='.(int) $record['id'], $return_to ?? 'inventory/'.$id).'#stock-received', 'attr') ?>"><?= $display($value) ?></a><?php else: ?><?= $display($value) ?><?php endif ?>
<?php if ($key === 'expiry_date' && !empty($record['expiry_date']) && $record['expiry_date'] < $clinicToday
    && isset($expiryAlerts[$record['balance_qty'] === null ? 'review_expiry' : 'batch_expiry'])
    && ($record['balance_qty'] === null || (int) $record['balance_qty'] > 0)): ?>
    <small class="<?= $record['balance_qty'] === null ? 'detail-warning' : 'record-expired-notice' ?>"><?= esc($tr($record['balance_qty'] === null ? 'batchReview' : 'batchExpired')) ?></small>
<?php endif ?>
<?php if ($key === 'reference' && !empty($record['linked_batch_id'])): ?>
    <small><?= esc($tr('batch')) ?> #<?= (int) $record['linked_batch_id'] ?> <?= esc($record['batch_lot_number'] ?? '') ?></small>
<?php endif ?>
<?php if ($key === 'reference' || ($key === 'lot_number' && !empty($record['source_movement_id']))):
    $linked = ($record['reference_type'] ?? '') === 'stock_correction';
    $sourceId = (int) ($key === 'lot_number' ? $record['source_movement_id'] : ($linked ? $record['reference_id'] : $record['id'])); ?>
    <a class="button secondary" href="<?= esc(workflow_context_url('inventory/'.$id.'?movement='.$sourceId.'&batch_page='.$batchPage, $return_to ?? null).'#stock-correction', 'attr') ?>"><?= esc(lang('StockCorrection.'.($canEdit && !$linked ? 'correct' : 'original'))) ?> <bdi>#<?= $sourceId ?></bdi></a>
<?php endif ?>
<?php if ($key === 'lot_number'): ?><small>#<?= (int) $record['id'] ?></small><?php endif ?>
<?php if($key==='created_at'&&!empty($record['notes'])): ?><small><?= esc($record['notes']) ?></small><?php endif; ?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table></div>
<?php if ($title === 'batchesLotsFoundation' && $records[0]['batch_count'] > $batchSize): ?>
<nav class="detail-actions" aria-label="<?= esc($tr($title), 'attr') ?>">
    <?php foreach ([-1=>'previous', 1=>'next'] as $step=>$label):
        $targetPage = $batchPage + $step;
        if ($targetPage < 1 || ($targetPage - 1) * $batchSize >= $records[0]['batch_count']) continue;
        $params = array_filter(['batch_page'=>$targetPage, 'return_to'=>$return_to ?? null, 'received'=>$received_stock['id'] ?? null]); ?>
        <a class="button secondary" href="<?= esc(site_url('inventory/'.$id).'?'.http_build_query($params).'#batches', 'attr') ?>"><?= esc(lang('Studio.'.$label)) ?></a>
    <?php endforeach ?>
</nav>
<?php endif ?>
<?php endif; ?></section><?php endforeach; ?>
<?php if($canEdit): ?>
<?php foreach(['receive'=>'receiveStock','adjust'=>'adjustStock','reorder'=>'addToReorderList','mapping'=>'addUpdateMapping'] as $action=>$label): $fieldPrefix='stock-'.$action; ?>
<dialog class="detail-dialog" id="stock-<?= $action ?>" aria-labelledby="stock-<?= $action ?>-title"><header><h2 id="stock-<?= $action ?>-title"><?= esc($tr($label)) ?></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header>
<form class="detail-dialog-form" method="post" action="<?= base_url($action==='reorder'?'inventory/reorder-list/add':'inventory/'.$id.'/'.($action==='mapping'?'supplier-link':$action)) ?>" <?= $action!=='mapping'?'data-stock-action="'.$action.'"':'' ?>><?= csrf_field() ?>
<?php if ($action === 'mapping'): ?>
    <?= view('components/studio_context') ?>
<?php endif ?>
<?php if ($action !== 'reorder'): ?>
    <input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>">
<?php endif ?>
<?php if($action==='mapping' && !empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?>
<?php if($action==='receive'):$field('quantity',$tr('receivedQty'),'number','min="1" step="1" required');$field('unit_cost',$tr('unitCost'),'number','min="0" step="0.01"',(string)$item['unit_price']);$field('lot_number',$tr('lot'));$field('batch_expiry_date',$tr('expiry'),'date'); ?>
<!-- The existing receive workflow uses ILS; no new costing/currency policy is introduced. --><input type="hidden" name="batch_currency" value="ILS">
<?php elseif($action==='adjust'): ?>
<div class="form-field"><label for="detail-type"><?= esc($tr('change')) ?></label><select name="type" id="detail-type"><option value="add"><?= esc(lang('Studio.stockAdd')) ?></option><option value="subtract"><?= esc(lang('Studio.stockSubtract')) ?></option></select></div><?php $field('adjustment',$tr('quantity'),'number','min="1" step="1" required'); ?>
<?php elseif ($action === 'reorder'): ?>
<input type="hidden" name="inventory_id" value="<?= $id ?>">
<input type="hidden" name="record_revision" value="<?= esc($reorder['record_revision'] ?? '', 'attr') ?>">
<dl class="record-summary detail-wide" id="reorder-context">
    <div><dt><?= esc($tr('item')) ?></dt><dd><bdi><?= esc($item['item_name']) ?></bdi> · <?= esc($tr('unit'.ucfirst($item['unit'] ?? 'pieces'))) ?></dd></div>
    <div><dt><?= esc($tr('reorderSupplier')) ?></dt><dd><bdi data-reorder-supplier><?= $display($reorder['supplier'] ?? null) ?></bdi></dd></div>
    <div><dt><?= esc($tr('reorderPending')) ?></dt><dd><bdi data-reorder-pending><?= $display($reorder['pending_qty'] ?? null) ?></bdi></dd></div>
</dl>
<?php $field('requested_qty', $tr('reorderAddQty'), 'number', 'min="1" max="2147483647" step="1" required aria-describedby="reorder-context reorder-help"', (string) ($reorder['suggested_qty'] ?? '')); ?>
<div class="form-field">
    <label for="reorder-total"><?= esc($tr('reorderTotal')) ?></label>
    <output id="reorder-total" data-reorder-total for="stock-reorder-requested_qty" dir="ltr"><?= isset($reorder) ? $reorder['pending_qty'] + $reorder['suggested_qty'] : '—' ?></output>
</div>
<p id="reorder-help" class="detail-wide"><?= esc($tr(isset($reorder) ? 'reorderDraftHelp' : 'reviewReorderSupplier')) ?></p>
<?php else: ?>
<div class="form-field detail-wide">
    <label for="detail-link_supplier_id"><?= esc($tr('supplier')) ?></label>
    <select name="link_supplier_id" id="detail-link_supplier_id" required
            <?= $missingSupplier ? 'aria-invalid="true" aria-describedby="stock-supplier-error"' : '' ?>>
        <option value=""><?= esc(lang('Studio.chooseOption')) ?></option>
        <?php foreach ($supplier_directory ?? [] as $supplier): ?>
            <option value="<?= (int) $supplier['id'] ?>"
                <?= (int) ($mappingDraft['link_supplier_id'] ?? 0) === (int) $supplier['id'] ? 'selected' : '' ?>>
                <?= esc($supplier['name']) ?>
            </option>
        <?php endforeach ?>
    </select>
</div>
<?php $field('supplier_sku',$tr('supplierSku'));$field('pack_size_label',$tr('packSize'));$field('preferred_order_qty',$tr('preferredQty'),'number','min="1" step="1"');$field('last_unit_price',$tr('lastPrice'),'number','min="0" step="0.01"'); ?>
<div class="form-field"><label for="detail-link_currency"><?= esc(lang('Finance.currency')) ?></label><select id="detail-link_currency" name="link_currency"><?php foreach(array_unique(array_merge($currencies ?? ['ILS'], array_column($mappingTerms, 'link_currency'))) as $currency): ?><option value="<?= esc($currency,'attr') ?>" <?= ($mappingDraft['link_currency'] ?? '') === $currency ? 'selected' : '' ?>><?= esc($currency) ?></option><?php endforeach; ?></select></div><?php $field('link_notes',$tr('notes')); ?>
<label class="detail-wide detail-checkbox"><input type="checkbox" name="is_preferred" value="1" <?= !$correctMapping || !empty($mappingDraft['is_preferred']) ? 'checked' : '' ?>><?= esc($tr('setAsPreferredSupplier')) ?></label>
<?php endif; ?>
<?php if(in_array($action,['receive','adjust'],true)):$field('reason',$tr('notes'));endif; ?>
<p class="form-notice form-notice--error detail-wide" role="alert" tabindex="-1" data-stock-error hidden></p>
<?php if ($action === 'mapping' && $correctMapping): ?>
    <p role="alert" tabindex="-1" class="form-notice form-notice--error detail-wide" id="stock-supplier-error" data-mapping-error><?= esc($tr($missingSupplier ? 'chooseLocalSupplier' : 'mappingInvalid')) ?></p>
<?php endif ?>
<?php if ($action === 'receive' || $action === 'adjust'): ?>
    <a class="button secondary" data-stock-review hidden href="<?= base_url('inventory/movements?inventory_id='.$id) ?>"><?= esc($tr('itemMovements')) ?></a>
    <a class="button secondary" data-stock-review hidden href="<?= esc(workflow_context_url('inventory/'.$id, $return_to ?? null), 'attr') ?>"><?= esc($tr('reviewItem')) ?></a>
<?php endif ?>
<?php if ($action === 'reorder'): ?>
    <button class="button secondary" type="button" data-reorder-refresh hidden><?= esc($tr('refreshReorder')) ?></button>
<?php endif ?>
<footer class="detail-actions detail-wide">
    <button class="button secondary" data-stock-cancel type="button"><?= esc(lang('Studio.cancel')) ?></button>
    <button class="button primary" type="submit" <?= $action === 'reorder' && !isset($reorder) ? 'disabled' : '' ?>><?= esc($tr(match ($action) {
        'mapping' => 'saveSupplierMapping', 'reorder' => 'reorderAdd', default => $label,
    })) ?></button>
</footer></form></dialog><?php endforeach; ?>
<dialog class="help-dialog detail-dialog" id="stock-mapping-confirm" aria-labelledby="mapping-confirm-title"><header><h2 id="mapping-confirm-title"><?= esc($tr('removeSupplierMappingConfirm')) ?></h2></header><div class="detail-dialog-form"><button class="button secondary" data-close><?= esc(lang('Studio.cancel')) ?></button><button class="button destructive" data-mapping-remove><?= esc($tr('removeItem')) ?></button></div></dialog>
<?php endif; ?>
<?php if($canDelete): ?><dialog class="help-dialog detail-dialog" id="stock-delete" aria-labelledby="stock-delete-title"><header><h2 id="stock-delete-title"><?= esc(lang('Studio.confirmDelete')) ?></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><form class="detail-dialog-form" method="post" action="<?= base_url('inventory/'.$id) ?>" data-stock-action="delete"><?= csrf_field() ?>
<input type="hidden" name="record_revision" value="<?= esc($delete_revision ?? '', 'attr') ?>"><p class="detail-wide"><?= esc($item['item_name']) ?></p><p class="form-notice form-notice--error detail-wide" role="alert" tabindex="-1" data-stock-error hidden></p>
<a class="button secondary" data-stock-review hidden href="<?= base_url('inventory') ?>"><?= esc($tr('backToInventory')) ?></a>
<button class="button secondary" type="button" data-stock-cancel><?= esc(lang('Studio.cancel')) ?></button><button class="button destructive" type="submit"><?= esc($tr('delete')) ?></button></form></dialog><?php endif; ?>
<script type="application/json" id="stock-config"><?= json_encode(['failed'=>lang('Inventory.stockOperationFailed'),'stockUnconfirmed'=>$tr('stockUnconfirmed'),'deleteUnconfirmed'=>$tr('deleteUnconfirmed'),'mappingTerms'=>$mappingTerms,'reorderDone'=>lang('Studio.reorderSaved'),'reorderUnconfirmed'=>lang('Inventory.reorderUnconfirmed'),'inventoryUrl'=>base_url('inventory')],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-item-detail.js') ?>?v=<?= esc(asset_version('assets/js/studio-item-detail.js')) ?>" defer></script><?= $this->endSection() ?>
