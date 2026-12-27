<?php include APPPATH.'Views/layouts/partials/view_permissions.php'; include APPPATH.'Views/layouts/partials/studio_icons.php'; if($v4Can('finance','create')):
$financeReopen = $financeRetry['draft']['source_modal'] ?? '';
$canCreateSalary = isset($expense_category_options['salaries']);
if (!$canCreateSalary && ($financeRetry['draft']['expense_category'] ?? '') === 'salaries') {
    $financeReopen = '';
}
$financeModes=['studio_finance_transaction'=>'transaction','studio_finance_transaction_reselect'=>'transaction','studio_finance_expense'=>'expense'];
$canEdit = $v4Can('finance', 'edit');
$composeData = array_merge($this->getData(), [
    'studioEditing' => false,
    'studioInDialog' => true,
    'return_to' => 'finance',
    'canReceiveInvoicePayment' => $v4Can('finance', 'view') && $canEdit,
    'can_initial_receipt' => config('FinanceCheckout')->enabled && $canEdit,
    'checkout_request_key' => bin2hex(random_bytes(24)),
]);
// Only the full expense page receives the employee directory and request key.
// Keep any salary draft that was already submitted before this change.
$salaryRetry = $financeReopen === 'studio_finance_expense' && ($financeRetry['draft']['expense_category'] ?? '') === 'salaries';
if (!$salaryRetry && empty($composeData['employee_request_key']) && isset($composeData['expense_category_options']['salaries'])) {
    unset($composeData['expense_category_options']['salaries']);
    $composeData['salaryFullPage'] = workflow_context_url('finance/expenses/create?category=salaries', 'finance');
}
$expenseRetry = $financeReopen === 'studio_finance_expense' ? $financeRetry : null;
$quick = !empty($clinic_today) && !empty($base_currency) && !$salaryRetry
    && (!$expenseRetry || (($expenseRetry['draft']['quick_expense'] ?? '') === '1'
        && ($expenseRetry['draft']['currency'] ?? '') === $base_currency));
?>
<dialog id="finance-create-dialog" class="studio-create-dialog studio-native-create" data-native-create-dialog data-pending="<?= esc(lang('Studio.submittingForm'),'attr') ?>" data-template-mode data-open-on-load="<?= isset($financeModes[$financeReopen])?'true':'false' ?>" data-reopen-mode="<?= esc($financeModes[$financeReopen]??'transaction','attr') ?>" data-full-page="<?= base_url('finance/create?return_to=finance') ?>" data-expense-full-page="<?= base_url('finance/expenses/create?return_to=finance') ?>" <?php if ($canCreateSalary): ?>data-salary-full-page="<?= base_url('finance/expenses/create?category=salaries&return_to=finance') ?>" <?php endif ?>data-transaction-title="<?= esc(lang('Finance.createTransaction'),'attr') ?>" data-transaction-submit="<?= esc(lang('Finance.createTransaction'),'attr') ?>" data-expense-submit="<?= esc(lang('Finance.recordExpense'),'attr') ?>" data-expense-title="<?= esc(lang('Finance.newExpense'),'attr') ?>" <?php if ($canCreateSalary): ?>data-salary-title="<?= esc(lang('Finance.recordSalary'),'attr') ?>" data-salary-submit="<?= esc(lang('Finance.recordSalary'),'attr') ?>" <?php endif ?>aria-labelledby="finance-create-title">
<header><h2 id="finance-create-title" data-native-title><?= esc(lang('Finance.createTransaction')) ?></h2><button type="button" class="icon-button" data-native-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header>
<div class="studio-create-dialog-body" data-native-body></div>
<section class="studio-create-discard" data-native-discard hidden><h3><?= esc(lang('Studio.discardTitle')) ?></h3><p><?= esc(lang('Studio.discardHelp')) ?></p><div><button type="button" class="button secondary" data-native-keep><?= esc(lang('Studio.keepEditing')) ?></button><button type="button" class="button destructive" data-native-confirm-discard><?= esc(lang('Studio.discardChanges')) ?></button></div></section>
<footer><a class="button secondary" data-native-fullpage href="<?= base_url('finance/create?return_to=finance') ?>"><?= esc(lang('UI.openFullPage')) ?></a><div><button class="button secondary" type="button" data-native-close><?= esc(lang('Studio.cancel')) ?></button><button class="button primary" type="submit" form="finance-create-form" data-native-submit data-checkout-label="<?= esc(lang('Finance.issueAndCollect'),'attr') ?>" data-invoice-label="<?= esc(lang('Finance.createInvoice'),'attr') ?>" data-payment-label="<?= esc(lang('Finance.recordPaymentLabel'),'attr') ?>"><?= esc(lang('Finance.createTransaction')) ?></button></div></footer>
<template data-native-template="transaction"><?= view('finance/partials/studio_transaction_form',array_merge($composeData, [
    'studioExpense' => false, 'financeRetry' => ($financeModes[$financeReopen] ?? '') === 'transaction' ? $financeRetry : null,
])) ?></template>
<template data-native-template="expense"><?= view($quick ? 'finance/partials/quick_expense' : 'finance/partials/studio_transaction_form',array_merge($composeData, [
    'studioExpense' => true, 'financeRetry' => $expenseRetry,
])) ?></template>
</dialog>
<script src="<?= base_url('assets/js/finance-calc.js') ?>?v=<?= esc(asset_version('assets/js/finance-calc.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-finance-entry.js') ?>?v=<?= esc(asset_version('assets/js/studio-finance-entry.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-provider-allocations.js') ?>?v=<?= esc(asset_version('assets/js/studio-provider-allocations.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-native-create.js') ?>?v=<?= esc(asset_version('assets/js/studio-native-create.js')) ?>" defer></script>
<?php endif ?>
