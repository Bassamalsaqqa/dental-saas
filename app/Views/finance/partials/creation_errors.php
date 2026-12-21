<?php
// Each dialog template owns its own summary. Only mounted controls are link targets.
$targets = [
    'patient_id'=>'patientSelect', 'transaction_type'=>'entry-type', 'service_type'=>'entry-service',
    'examination_id'=>'examinationSelect', 'counterparty_name'=>'expenseCounterpartyInput',
    'supplier_id'=>'expenseSupplierSelect', 'expense_category'=>'expense-category',
    'amount_original'=>'amountOriginal', 'currency'=>'currencySelect', 'exchange_rate'=>'exchangeRate',
    'payment_method'=>'paymentMethod', 'payment_status'=>'entry-payment-status', 'amount_paid'=>'entry-amount-paid',
    'discount_amount'=>'discountAmount', 'tax_percentage'=>'taxPercentage', 'transaction_date'=>'entry-transaction_date',
    'paid_date'=>'entry-paid_date', 'due_date'=>'entry-due_date', 'employee_id'=>'expense-employee',
    'from_account'=>'transfer-from_account', 'to_account'=>'transfer-to_account', 'transfer_type'=>'transfer-type',
    'transfer_date'=>'transfer-date', 'amount'=>'transfer-amount',
];
?>
<section class="form-notice form-notice--error" role="alert" tabindex="-1" data-native-errors
    <?= !empty($focusSummary) ? 'autofocus' : '' ?>>
    <?php if (!empty($rejection['error'])): ?><p><?= esc($rejection['error']) ?></p><?php endif ?>
    <?php if (!empty($rejection['errors'])): ?>
        <h2><?= esc(lang('Studio.checkFields')) ?></h2>
        <ul>
        <?php foreach ($rejection['errors'] as $field => $message): ?>
            <?php $target = $targets[$field] ?? null;
            if (str_starts_with($message, 'Finance.')) $message = lang($message);
            if (!empty($drawerPrefix)) {
                $target = in_array($field, ['amount_original', 'currency', 'exchange_rate', 'payment_method', 'discount_amount', 'tax_percentage', 'examination_id'], true)
                    ? $drawerPrefix . '_' . $target : null;
            } ?>
            <li><?php if ($target): ?><a href="#<?= esc($target, 'attr') ?>"><?= esc($message) ?></a><?php else: ?><?= esc($message) ?><?php endif ?></li>
        <?php endforeach ?>
        </ul>
    <?php endif ?>
    <?php if (!empty($rejection['reattach'])): ?><p><?= esc(lang('Finance.reattachFile')) ?></p><?php endif ?>
</section>
