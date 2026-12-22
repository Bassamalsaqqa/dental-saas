<?php
$copy = static fn(string $key) => lang('StockCorrection.'.$key);
$source = $correction['source'] ?? null;
$back = workflow_context_url('inventory/'.$id.'?batch_page='.$batchPage, $return_to ?? null);
$canViewFinance = isset($v4Can) ? (bool) $v4Can('finance', 'view') : has_permission('finance', 'view');
$dependency = $source ? \App\Services\InventoryCorrection::dependencyType($source) : null;
$unchanged = $source ? \App\Services\InventoryCorrection::unchangedScope($source) : [];
?>
<section class="record-panel" id="stock-correction" tabindex="-1">
    <h2><?= esc($copy($canEdit ? 'correct' : 'original')) ?></h2>
    <?php if ($source):
        $batch = $correction['batch'] ?? null;
        $subtract = (int) $source['quantity_change'] > 0; ?>
        <p><bdi><?= esc($item['item_name']) ?></bdi> · <?= esc($movementLabel($source['movement_type'])) ?>
            <bdi>#<?= (int) $source['id'] ?></bdi> · <bdi><?= esc(formatDateTime($source['created_at'])) ?></bdi>
            · <?= esc($tr('change')) ?> <bdi><?= (int) $source['quantity_change'] ?></bdi>
            · <?= esc($tr('cost')) ?> <bdi><?= isset($source['unit_cost']) ? esc(formatCurrency($source['unit_cost'])) : '—' ?></bdi>
            · <bdi><?= esc($movementReference($source)) ?></bdi>
        </p>
        <?php if ($source['batch_id'] !== null): ?>
            <p><?= esc($tr('batch')) ?> <bdi>#<?= (int) $source['batch_id'] ?> <?= esc($batch['lot_number'] ?? '') ?></bdi>
                · <?= esc($tr('expiry')) ?> <bdi><?= esc($batch['expiry_date'] ?? '—') ?></bdi>
                · <?= esc($tr('remainingQty')) ?> <bdi><?= esc($batch['balance_qty'] ?? '—') ?></bdi></p>
        <?php endif ?>
        <p><?= esc($copy('already')) ?> <bdi><?= (int) $correction['corrected'] ?></bdi> · <?= esc($copy('scope')) ?></p>
        <?php if ($unchanged): ?>
            <div class="detail-wide">
                <h3><?= esc($copy('unchangedTitle')) ?></h3>
                <ul>
                    <?php foreach ($unchanged as $unchangedKey): ?>
                        <li><?= esc($copy($unchangedKey)) ?></li>
                    <?php endforeach ?>
                </ul>
            </div>
        <?php endif ?>
        <?php if ($dependency === 'receipt'): ?>
            <div class="detail-wide" data-correction-dependencies>
                <?php if ($canViewFinance): ?>
                    <?php if (!empty($correctionBills)): ?>
                        <p><?= esc($copy('reviewLinkedBills')) ?></p>
                        <ul class="detail-actions">
                            <?php foreach ($correctionBills as $bill): ?>
                                <li><a class="button secondary" href="<?= esc(site_url('finance/' . (int) $bill['id']), 'attr') ?>"><bdi><?= esc($bill['transaction_id']) ?></bdi></a></li>
                            <?php endforeach ?>
                        </ul>
                    <?php else: ?>
                        <p><?= esc($copy('noLinkedBills')) ?></p>
                    <?php endif ?>
                <?php else: ?>
                    <p><?= esc($copy('reviewBillsFinance')) ?></p>
                <?php endif ?>
                <div class="detail-actions">
                    <a class="button secondary" href="<?= esc(workflow_context_url('inventory/'.$id.'?received='.(int) $source['id'], $return_to ?? 'inventory/'.$id).'#stock-received', 'attr') ?>"><?= esc($copy('reviewReceipt')) ?></a>
                </div>
            </div>
        <?php elseif ($dependency === 'usage'): ?>
            <div class="detail-actions" data-correction-dependencies>
                <a class="button secondary" href="<?= esc(workflow_context_url('inventory/usage-history', 'inventory/'.$id), 'attr') ?>"><?= esc($copy('reviewUsage')) ?></a>
            </div>
        <?php elseif ($dependency === 'original'): ?>
            <div class="detail-actions" data-correction-dependencies>
                <a class="button secondary" href="<?= esc(workflow_context_url('inventory/'.$id.'?movement='.(int) $source['reference_id'].'&batch_page='.$batchPage, $return_to ?? null).'#stock-correction', 'attr') ?>"><?= esc($copy('original')) ?> <bdi>#<?= (int) $source['reference_id'] ?></bdi></a>
            </div>
        <?php endif ?>
    <?php endif ?>
    <?php if (!empty($correction['history'])): ?>
        <h3><?= esc($copy('history')) ?></h3>
        <ul data-correction-history>
            <?php foreach ($correction['history'] as $entry): ?>
                <li><bdi>#<?= (int) $entry['id'] ?></bdi> · <bdi><?= esc(formatDateTime($entry['created_at'])) ?></bdi>
                    · <bdi><?= (int) $entry['quantity_change'] ?></bdi> · <bdi><?= esc($entry['notes']) ?></bdi></li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
    <?php if (!$canEdit || empty($correction['limit'])): ?>
        <p class="detail-warning"><?= esc($copy($canEdit ? ($correction['blocked'] ?? 'blocked') : 'restricted')) ?></p>
        <div class="detail-actions">
            <a class="button secondary" href="<?= esc($back.'#batches','attr') ?>"><?= esc($tr('batchReview')) ?></a>
            <a class="button secondary" href="<?= esc(base_url('inventory/movements?inventory_id='.$id),'attr') ?>"><?= esc($tr('itemMovements')) ?></a>
        </div>
    <?php else: ?>
        <form class="detail-dialog-form" method="post" action="<?= base_url('inventory/'.$id.'/adjust') ?>"
              data-stock-action="adjust" data-correction="<?= $subtract ? -1 : 1 ?>" data-before="<?= (int) $item['quantity'] ?>"
              data-balance="<?= esc($batch['balance_qty'] ?? '', 'attr') ?>"
              data-replace-reasons="<?= esc(implode(',', \App\Services\InventoryCorrection::REPLACEMENT_REASONS), 'attr') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="record_revision" value="<?= esc($record_revision, 'attr') ?>">
            <input type="hidden" name="source_movement_id" value="<?= (int) $source['id'] ?>">
            <div class="form-field"><label for="correction-reason"><?= esc($copy('reason')) ?></label>
                <select id="correction-reason" name="correction_reason" required>
                    <option value=""><?= esc($copy('choose')) ?></option>
                    <?php foreach (\App\Services\InventoryCorrection::choices($source) as $code): ?>
                        <option value="<?= esc($code,'attr') ?>"><?= esc($copy($code)) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field"><label for="correction-qty"><?= esc(lang($subtract ? 'Studio.stockSubtract' : 'Studio.stockAdd')) ?>
                · <?= esc($tr('unit'.ucfirst($item['unit'] ?? 'pieces'))) ?> (1–<?= (int) $correction['limit'] ?>)</label>
                <input type="number" id="correction-qty" name="adjustment" min="1" max="<?= (int) $correction['limit'] ?>" step="1" required>
            </div>
            <div class="form-field"><label for="correction-note"><?= esc($tr('notes')) ?></label><input id="correction-note" name="reason" maxlength="180"></div>
            <p class="detail-wide" aria-live="polite"><?= esc($copy('quantityOnlyBadge')) ?> · <?= esc($tr('recordedStock')) ?> <bdi dir="ltr"><?= (int) $item['quantity'] ?> → <output data-after>—</output></bdi>
                <?php if ($batch): ?> · <?= esc($tr('batch')) ?> <bdi dir="ltr"><?= (int) $batch['balance_qty'] ?> → <output data-lot-after>—</output></bdi><?php endif ?>
            </p>
            <p class="detail-wide detail-warning" data-replace hidden><?= esc($copy('replace')) ?></p>
            <?php foreach (\App\Services\InventoryCorrection::choices($source) as $code):
                $guideKey = \App\Services\InventoryCorrection::guidanceKey($code);
                if ($guideKey === null) continue; ?>
                <p class="detail-wide" data-replace-guide="<?= esc($code, 'attr') ?>" hidden><?= esc($copy($guideKey)) ?></p>
            <?php endforeach ?>
            <p class="form-notice form-notice--error detail-wide" role="alert" tabindex="-1" data-stock-error hidden></p>
            <a class="button secondary" data-stock-review hidden href="<?= base_url('inventory/movements?inventory_id='.$id) ?>"><?= esc($tr('itemMovements')) ?></a>
            <footer class="detail-actions detail-wide">
                <a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang('Studio.cancel')) ?></a>
                <button class="button primary" type="submit"><?= esc($copy('save')) ?></button>
            </footer>
        </form>
    <?php endif ?>
</section>
