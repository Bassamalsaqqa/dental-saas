<?php
/** Two columns shared by the invoice directory and the clinic's recent invoices. */
foreach (['paid','due'] as $field): ?>
    <td>
        <?php if ($balance[$field] !== null && $balance['unit'] !== 'UNKNOWN' && !$balance['review']): ?>
            <bdi dir="ltr"><?= esc($balance['unit']) ?> <?= \App\Services\PlatformInvoiceOverview::amount($balance[$field]) ?></bdi>
        <?php else: ?>—<?php endif ?>
    </td>
<?php endforeach ?>
