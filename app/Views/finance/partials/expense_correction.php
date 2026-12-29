<?php
use App\Services\ExpenseCorrection;
use App\Services\FinanceDocumentSummary;
use App\Services\InvoiceCorrectionMoney;

$label = static fn($key)=>esc(lang('ExpenseCorrection.'.$key));
$summary = static function ($p) use ($liquidity_account_options) {
    return esc(implode(' · ', [$p['payment_date'], $p['amount'], FinanceDocumentSummary::method($p['payment_method']),
        $liquidity_account_options[$p['liquidity_account']] ?? '—']));
};
$cashiers = [];
foreach ($payments as $row) {
    $cashiers[(int)$row['created_by']] = trim(($row['creator_first_name'] ?? '').' '.($row['creator_last_name'] ?? ''));
}
$reference = static function (int $receipt, int $actor) use ($cashiers,$label) { ?>
    <span data-payment="<?= $receipt ?>" data-operator="<?= $actor ?>"><?= $label('payment') ?> <bdi>#<?= $receipt ?></bdi>
        · <?= $label('cashier') ?> <bdi><?= esc($cashiers[$actor] ?? '') ?> #<?= $actor ?></bdi></span>
<?php };
$identity = static function () { ?>
    <?= csrf_field() ?>
    <input type="hidden" name="rendered_clinic_id" value="<?= (int)session('active_clinic_id') ?>">
    <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(),'attr') ?>">
<?php };
$endpoint = esc(site_url('finance/'.(int)$finance['id'].'/expense-correction'),'attr');
$plan = $expenseReview['plan'];
?>
<section id="expense-correction" tabindex="-1" class="fr-panel">
<?php if ($plan): ?>
    <h2><?= $label('title') ?></h2>
    <p><?php $reference((int)$plan['input']['receipt'],$plan['collector']) ?></p>
    <dl class="correction-comparison">
        <div><dt><?= $label('before') ?></dt><dd><?= $summary($plan['before']) ?></dd></div>
        <div><dt><?= $label('after') ?></dt><dd><?= $plan['after'] ? $summary($plan['after']) : $label('removed') ?></dd></div>
    </dl>
    <?php if ($plan['after']): ?>
        <?php if (\App\Services\FinanceTreasuryService::unusualExpense($plan['after']['payment_method'],$plan['after']['liquidity_account'])): ?>
            <p class="form-notice"><?= $label('warning') ?></p>
        <?php endif ?>
        <?php if ($plan['before']['amount']==$plan['after']['amount']): ?><p><?= $label('same') ?></p><?php endif ?>
    <?php endif ?>
    <p><?= $label('due') ?> · <bdi dir="ltr"><?= esc(InvoiceCorrectionMoney::decimal($plan['due']).' → '.$plan['remaining'].' '.$plan['unit']) ?></bdi></p>
    <p><?= $label('reason') ?> · <?= esc($plan['input']['reason']) ?></p>
    <form method="post" action="<?= $endpoint ?>">
        <?php $identity() ?>
        <input type="hidden" name="preview" value="<?= esc($expenseReview['token'],'attr') ?>">
        <input type="hidden" name="confirm" value="<?= esc($plan['revision'],'attr') ?>">
        <button type="submit" class="button primary"><?= $label($plan['after']?'confirm':'confirmReverse') ?></button>
        <button type="submit" class="button secondary" name="cancel" value="1"><?= $label('cancel') ?></button>
    </form>
<?php else: ?>
    <?php if ($expenseReview['notice']): ?><p role="status"><?= $label($expenseReview['notice']) ?></p><?php endif ?>
    <?php if ($expenseReview['items']): ?>
    <h2><?= $label('title') ?></h2>
        <p><?= $label('help') ?></p>
        <?php foreach ($expenseReview['items'] as $pid=>$item): ?>
        <details <?= count($expenseReview['items'])===1?'open':'' ?>>
            <summary class="correction-identity"><?php $reference((int)$pid,(int)($expenseReview['operators'][$pid] ?? $item['created_by'])) ?><br><?= $summary($item) ?></summary>
            <form method="post" class="studio-form" action="<?= $endpoint ?>">
                <?php $identity() ?>
                <input type="hidden" name="receipt" value="<?= (int)$pid ?>">
                <div class="form-grid">
                    <label class="form-field"><?= esc(lang('Finance.paymentMethod')) ?>
                        <select name="method" required>
                        <?php foreach (ExpenseCorrection::METHODS as $method): ?>
                            <option value="<?= esc($method) ?>" <?= $method===$item['payment_method']?'selected':'' ?>><?= esc(FinanceDocumentSummary::method($method)) ?></option>
                        <?php endforeach ?>
                        </select>
                    </label>
                    <label class="form-field"><?= esc(lang('Finance.paidFromAccount')) ?>
                        <select name="account" required>
                        <?php foreach ($liquidity_account_options as $value=>$text): ?>
                            <option value="<?= esc($value,'attr') ?>" <?= $value===$item['liquidity_account']?'selected':'' ?>><?= esc($text) ?></option>
                        <?php endforeach ?>
                        </select>
                    </label>
                    <label class="form-field"><?= $label('amount') ?> (<?= esc($bookedUnit ?? $item['booked_unit']) ?>)
                        <input name="amount" type="number" min="0.01" step="0.01" required value="<?= esc($item['amount'],'attr') ?>">
                    </label>
                    <label class="form-field"><?= $label('day') ?>
                        <input name="day" type="date" required value="<?= esc($item['payment_date'],'attr') ?>">
                    </label>
                </div>
                <p><?= $label('checks') ?></p>
                <label class="form-field"><?= $label('reason') ?><input name="reason" maxlength="300" required></label>
                <button class="button primary" name="operation" value="replace"><?= $label('review') ?></button>
                <button class="button secondary" name="operation" value="reverse"><?= $label('reverse') ?></button>
            </form>
        </details>
        <?php endforeach ?>
    <?php elseif (!$expenseReview['history']): ?><p><?= $label('blocked') ?></p><?php endif ?>
<?php endif ?>
<?php if ($expenseReview['history']): ?>
    <details><summary><?= $label('history') ?></summary>
    <?php foreach ($expenseReview['history'] as $change): ?>
        <p><?php $reference((int)$change['original_id'],(int)$change['collection_operator']) ?></p>
        <p><?= esc($change['at']) ?> · <?= esc($change['reason']) ?></p>
        <p><?= $label('before') ?> · <?= $summary($change['previous']) ?></p>
        <p><?= $label('after') ?> · <?= $change['replacement'] ? $summary($change['replacement']) : $label('reversed') ?></p>
    <?php endforeach ?>
    </details>
<?php endif ?>
</section>
