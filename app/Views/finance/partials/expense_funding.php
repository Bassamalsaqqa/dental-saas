<?php
$treasuryDefaults = [];
foreach (\App\Services\ExpenseCorrection::METHODS as $methodKey) {
    $treasuryDefaults[$methodKey] = (new \App\Services\FinanceTreasuryService())->defaultLiquidityAccount($methodKey,'out','expense');
}
?>
<p data-expense-funding="<?= esc(json_encode($treasuryDefaults, JSON_THROW_ON_ERROR),'attr') ?>" aria-live="polite">
    <span data-check-source hidden><?= esc(lang('ExpenseCorrection.checks')) ?></span>
    <strong data-source-warning hidden><?= esc(lang('ExpenseCorrection.warning')) ?></strong>
</p>
