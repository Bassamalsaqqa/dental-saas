<?php
// A paid expense in the displayed base currency. Bills and payroll keep the full form.
$expense_category_options = array_diff_key($expense_category_options, array_flip(\App\Services\FinanceWebMoney::FULL_EXPENSE_ONLY));
$draft = $financeRetry['draft'] ?? [];
$value = static fn(string $key, string $default = '') => (string) ($draft[$key] ?? $default);
$details = !empty($financeRetry) || !empty($selected_supplier_id);
?>
<form method="post" class="studio-form" data-quick-expense action="<?= base_url('finance/expenses/store') ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <?= view('components/studio_context') ?>
    <?php if ($financeRetry): ?>
        <?= view('finance/partials/creation_errors', ['rejection'=>$financeRetry]) ?>
    <?php endif ?>
    <input type="hidden" name="return_to" value="finance">
    <input type="hidden" name="transaction_type" value="expense">
    <input type="hidden" name="request_key" value="<?= esc($value('request_key', bin2hex(random_bytes(24))), 'attr') ?>">
    <input type="hidden" name="quick_expense" value="1">
    <input type="hidden" name="currency" value="<?= esc($base_currency, 'attr') ?>">
    <input type="hidden" name="payment_status" value="paid">
    <section class="form-section">
        <h3><?= esc(lang('Finance.quickPaid')) ?></h3>
        <div class="form-grid">
            <div class="form-field">
                <label for="amountOriginal"><?= esc(lang('Finance.amount')) ?> (<?= esc($base_currency) ?>)</label>
                <input id="amountOriginal" type="number" inputmode="decimal" name="amount_original" dir="ltr" min="0.01" step="0.01" required value="<?= esc($value('amount_original'), 'attr') ?>">
            </div>
            <div class="form-field">
                <label for="expense-category"><?= esc(lang('Finance.expenseCategoryRequired')) ?></label>
                <select id="expense-category" name="expense_category" required>
                    <option value=""><?= esc(lang('Finance.selectCategory')) ?></option>
                    <?php foreach ($expense_category_options as $key=>$label): ?>
                        <option value="<?= esc($key,'attr') ?>" <?= $value('expense_category') === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field">
                <label for="paymentMethod"><?= esc(lang('Finance.paymentMethod')) ?></label>
                <select name="payment_method" id="paymentMethod" required>
                    <option value=""><?= esc(lang('Finance.selectMethod')) ?></option>
                    <?php foreach (['cash'=>'cash','card'=>'card','bank_transfer'=>'bankTransfer','check'=>'check','other'=>'other'] as $key=>$label): ?>
                        <option value="<?= $key ?>" <?= $value('payment_method') === $key ? 'selected' : '' ?>><?= esc(lang('Finance.'.$label)) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field" id="expenseLiquidityAccountField">
                <label for="expenseLiquidityAccount"><?= esc(lang('Finance.paidFromAccount')) ?></label>
                <select name="liquidity_account" id="expenseLiquidityAccount">
                    <option value=""><?= esc(lang('Finance.selectAccount')) ?></option>
                    <?php foreach (\App\Services\FinanceTreasuryService::ACCOUNTS as $key): ?>
                        <option value="<?= esc($key) ?>" <?= $value('liquidity_account')===$key?'selected':'' ?>><?= esc(lang('Finance.liquidityAccount.'.$key)) ?></option>
                    <?php endforeach ?>
                </select>
                <?php include APPPATH.'Views/finance/partials/expense_funding.php'; ?>
            </div>
            <div class="form-field">
                <label for="entry-transaction_date"><?= esc(lang('Finance.paymentDate')) ?></label>
                <input type="date" dir="ltr" id="entry-transaction_date" name="transaction_date" required value="<?= esc($value('transaction_date', $clinic_today), 'attr') ?>">
            </div>
        </div>
    </section>
    <details class="form-section" <?= $details ? 'open' : '' ?>>
        <summary class="button secondary"><?= esc(lang('Finance.optionalDetails')) ?></summary>
        <div class="form-grid">
            <div class="form-field">
                <label for="expenseSupplierSelect"><?= esc(lang('Finance.linkedSupplierOptional')) ?></label>
                <select name="supplier_id" id="expenseSupplierSelect" data-studio-local-picker data-clear-label="<?= esc(lang('Studio.clear'),'attr') ?>" data-search-empty="<?= esc(lang('Studio.emptyList'),'attr') ?>">
                    <option value=""><?= esc(lang('Finance.selectSupplierOptional')) ?></option>
                    <?php foreach ($supplier_directory ?? [] as $supplier): ?>
                        <option value="<?= (int)$supplier['id'] ?>" <?= $value('supplier_id', (string)($selected_supplier_id ?? '')) === (string)$supplier['id'] ? 'selected' : '' ?>><?= esc($supplier['name']) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field"><label for="quick-reference"><?= esc(lang('Finance.reference')) ?></label>
                <input id="quick-reference" name="description" maxlength="150" value="<?= esc($value('description'),'attr') ?>"></div>
            <div class="form-field"><label for="quick-notes"><?= esc(lang('Finance.notes')) ?></label>
                <textarea id="quick-notes" name="notes" rows="2"><?= esc($value('notes')) ?></textarea></div>
            <?php if (!empty($canAttachBill)): ?><?= view('finance/partials/bill_attachment', ['canAttachBill'=>true, 'expense_attachment'=>null]) ?><?php endif ?>
        </div>
    </details>
    <p class="form-help"><?= esc(lang('Finance.quickBillHelp')) ?></p>
    <?php if (!empty($salaryFullPage)): ?><a class="button secondary" href="<?= esc($salaryFullPage,'attr') ?>"><?= esc(lang('Finance.recordSalary')) ?></a><?php endif ?>
</form>
