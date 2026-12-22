<?php
use App\Services\InvoiceCorrectionMoney as Money;

$t = static fn(string $key): string => esc(lang('ReceiptLink.'.$key));
$url = site_url('finance/'.(int)$record['id']);
$action = esc($url.'/receipt-link', 'attr');
$clinic = (int)$record['clinic_id'];
$review = $panel['review'] ?? null;
$choices = $panel['choices'] ?? null;
$unit = $panel['unit'] ?? '';
$funds = $panel['funds'] ?? null;
if (!$funds && !$review && !$panel['history'] && empty($panel['restricted']) && empty($panel['message'])) return;
?>
<section class="fr-panel receipt-links" id="receipt-links" tabindex="-1" aria-label="<?= $t('history') ?>">
    <?php if (!empty($panel['message'])): ?>
        <strong tabindex="-1" autofocus role="status"><?= $t($panel['message']) ?></strong>
    <?php endif ?>
    <?php if ($review):
        $preview = $review['preview'];
        [$file,$first,$last] = $preview['identity'];
        $operation = $preview['operation'];
    ?>
        <h2 tabindex="-1" autofocus><?= $t($operation) ?> · <bdi dir="ltr"><?= esc($preview['amount'].' '.$preview['unit']) ?></bdi></h2>
        <p><bdi><?= esc($first.' '.$last) ?></bdi> · <bdi dir="ltr"><?= esc($file) ?></bdi> · <?= $t('receipt') ?> <bdi dir="ltr"><?= esc($preview['number']) ?></bdi></p>
        <?php foreach ($preview['changes'] as $change): ?>
            <p><?= $t('invoice') ?> <bdi dir="ltr"><?= esc($change['number']) ?></bdi> ·
                <?= $t('before') ?> <bdi dir="ltr"><?= esc($change['before'].' '.$preview['unit']) ?></bdi> ·
                <strong><?= $t('after') ?> <bdi dir="ltr"><?= esc($change['after'].' '.$preview['unit']) ?></bdi></strong></p>
        <?php endforeach ?>
        <?php if ($operation !== 'void'): ?>
            <p><?= $t('available') ?> <bdi dir="ltr"><?= esc($preview['available'].' '.$preview['unit']) ?></bdi></p>
        <?php endif ?>
        <p><?= $t('reason') ?> · <bdi><?= esc($preview['reason']) ?></bdi></p>
        <strong><?= $t($operation === 'void' ? 'noRefund' : 'cash') ?></strong>
        <form method="post" action="<?= $action ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_clinic_id" value="<?= $clinic ?>">
            <input type="hidden" name="key" value="<?= esc($review['input']['key'],'attr') ?>">
            <input type="hidden" name="confirm" value="1">
            <button type="submit" class="button primary"><?= $t('confirm_'.$operation) ?></button>
            <a class="button secondary" href="<?= esc($url.'#receipt-links','attr') ?>"><?= $t('cancel') ?></a>
        </form>
    <?php elseif (!empty($panel['restricted'])): ?>
        <p><?= $t('restricted') ?></p>
    <?php elseif ($funds): ?>
        <p><?= $t('available') ?> <strong><bdi dir="ltr"><?= esc(Money::decimal($funds['free']).' '.$unit) ?></bdi></strong></p>
        <?php if (!$choices): ?>
            <a class="button secondary" href="<?= esc($url.'?correct=1#receipt-links','attr') ?>"><?= $t('correct') ?></a>
        <?php else:
            $linked = array_filter($funds['linked']);
            $numbers = array_column($panel['history'], 'invoice_number', 'invoice_id');
            $onlySource = count($linked) === 1 ? (int)array_key_first($linked) : null;
            $options = static function (?int $exclude = null) use ($choices,$unit) { ?>
                <option value="">—</option>
                <?php foreach ($choices['rows'] as $choice): if ((int)$choice['id'] === $exclude) continue; ?>
                    <option value="<?= (int)$choice['id'] ?>" dir="ltr"><?= esc($choice['number'].' · '.$choice['date'].' · '.Money::decimal(Money::cents($choice['due'])).' '.$unit) ?></option>
                <?php endforeach ?>
            <?php };
            $tasks = [];
            if ($choices['rows'] && $funds['free']) $tasks[] = 'apply';
            if ($linked && array_diff(array_column($choices['rows'],'id'), [$onlySource])) $tasks[] = 'move';
            if ($funds['free'] === $panel['total']) $tasks[] = 'void';
        ?>
            <h2 tabindex="-1" autofocus><?= $t('correct') ?></h2>
            <?php if ($choices['uncertain'] || $choices['incompatible']): ?><p><?= $t('partial') ?></p>
            <?php elseif (!$choices['rows']): ?><p><?= $t('none') ?></p><?php endif ?>
            <?php foreach (['previous'=>-1,'next'=>1] as $label=>$step):
                $page = $choices['page'] + $step;
                if ($page < 1 || $page > $choices['pages']) continue; ?>
                <a class="button secondary" href="<?= esc($url.'?correct=1&page='.$page.'#receipt-links','attr') ?>"><?= $t($label) ?></a>
            <?php endforeach ?>
            <?php if (!$tasks && $choices['rows']): ?><p><?= $t('restricted') ?></p><?php endif ?>
            <?php foreach ($tasks as $op): ?>
            <details name="receipt-correction">
                <summary><?= $t($op) ?></summary>
                <form method="post" action="<?= $action ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="rendered_clinic_id" value="<?= $clinic ?>">
                    <input type="hidden" name="key" value="<?= bin2hex(random_bytes(16)) ?>">
                    <input type="hidden" name="operation" value="<?= $op ?>">
                    <p><?= $t($op === 'void' ? 'noRefund' : 'cash') ?></p>
                    <?php if ($op === 'move'): ?>
                        <label><?= $t('from') ?><select name="from" required>
                            <option value="">—</option>
                            <?php foreach ($linked as $id=>$cents): ?>
                                <option value="<?= (int)$id ?>" dir="ltr"><?= esc(($numbers[$id] ?? lang('Finance.unknown')).' · '.Money::decimal($cents).' '.$unit) ?></option>
                            <?php endforeach ?>
                        </select></label>
                    <?php endif ?>
                    <?php if ($op !== 'void'): ?>
                        <label><?= $t('target') ?><select required name="target"><?php $options($op === 'move' ? $onlySource : null) ?></select></label>
                        <label><?= $t('amount') ?> <bdi><?= esc($unit) ?></bdi><input inputmode="decimal" name="amount" dir="ltr" required></label>
                        <?php if ($op === 'apply' && count($choices['rows']) > 1): ?>
                        <details><summary><?= $t('split') ?></summary>
                            <label><?= $t('second') ?><select name="second"><?php $options() ?></select></label>
                            <label><?= $t('secondAmount') ?><input name="split" inputmode="decimal" dir="ltr"></label>
                        </details>
                        <?php endif ?>
                    <?php endif ?>
                    <label><?= $t('reason') ?><input name="reason" list="why-<?= $op ?>" required maxlength="240" dir="auto"></label>
                    <datalist id="why-<?= $op ?>">
                        <?php if ($op === 'void'): ?>
                            <option value="<?= esc(lang('Finance.voidDuplicate'),'attr') ?>"></option>
                            <option value="<?= esc(lang('Finance.voidNotReceived'),'attr') ?>"></option>
                        <?php else: ?>
                            <option value="<?= $t($op === 'apply' ? 'separate' : 'wrongInvoice') ?>"></option>
                        <?php endif ?>
                    </datalist>
                    <button type="submit" class="button primary"><?= $t('review') ?></button>
                </form>
            </details>
            <?php endforeach ?>
            <a class="button secondary" href="<?= esc($url.'#receipt-links','attr') ?>"><?= $t('cancel') ?></a>
        <?php endif ?>
    <?php endif ?>
    <?php if ($panel['history']): ?>
        <h2><?= $t('history') ?></h2>
        <?php foreach (array_reverse($panel['history']) as $entry):
            $invoice = $record['transaction_type'] === 'invoice';
            $other = $entry[$invoice ? 'receipt_id' : 'invoice_id']; ?>
            <p><bdi dir="ltr"><?= esc($entry['business_date']) ?></bdi> ·
                <strong><?= $t(['apply'=>'applied','move'=>'moved','void'=>'voided'][$entry['operation']]) ?></strong>
                <bdi dir="ltr"><?= esc($entry['amount_base'].' '.$entry['currency']) ?></bdi>
                <?php if ($other): ?>
                    <a href="<?= esc(site_url('finance/'.(int)$other).'#receipt-links','attr') ?>"><?= $t($invoice ? 'receipt' : 'invoice') ?> <bdi dir="ltr"><?= esc($entry[$invoice ? 'receipt_number' : 'invoice_number'] ?? lang('Finance.unknown')) ?></bdi></a>
                <?php endif ?>
                · <bdi><?= esc($entry['reason']) ?></bdi>
            </p>
        <?php endforeach ?>
    <?php endif ?>
</section>
