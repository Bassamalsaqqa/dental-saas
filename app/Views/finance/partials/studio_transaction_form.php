<?php
helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php';$finance=$finance??[];$editing=!empty($studioEditing);$expense=!empty($studioExpense);$baseCurrency=$base_currency??settings()->get('currency','ILS');
$financeRetry = $editing ? null : ($financeRetry ?? null);
$picker = !$editing && !$expense ? \App\Services\InvoicePickerState::resolve(
    !empty($studioInDialog) ? 'studio_finance_transaction' : 'finance_create', (int) ($patients[0]['id'] ?? 0), $transaction_type_preset ?? '',
    $clinical_charge_lines ?? [], $selected_clinical_charge_line_ids ?? [], $financeRetry['draft'] ?? []
) : null;
$editDraft = $expense ? ($expenseDraft ?? []) : ($directDraft ?? []);
$value = static function ($name, $default = '') use ($picker, $editing, $finance, $editDraft, $financeRetry) {
    if ($editing) {
        $fallback = $name === 'exchange_rate' ? $default : ($finance[$name] ?? $default);
        if ($finance['transaction_type'] === 'invoice') {
            return $fallback;
        }
        return is_scalar($editDraft[$name] ?? null) ? $editDraft[$name] : $fallback;
    }
    if ($picker && $picker['type'] === 'invoice') {
        if ($picker['blocked'] && in_array($name, ['amount_original', 'service_details', 'initial_payment_amount', 'initial_receipt'], true)) {
            return '';
        }
        if ($name === 'exchange_rate' && !$picker['restoreRate']) {
            return $default;
        }
        if ($picker['quote'] && $name === 'amount_original') {
            return number_format($picker['quote']['total'], 2, '.', '');
        }
        if ($picker['quote'] && $name === 'currency') {
            return $picker['quote']['currency'];
        }
    }
    return $financeRetry['draft'][$name] ?? $default;
};
$type = $picker['type'] ?? (string) $value('transaction_type', $expense ? 'expense' : ($transaction_type_preset ?? ''));
$rawCategory=$financeRetry ? null : service('request')->getGet('category');$canonicalCategoryKeys=is_array($expense_category_options??null)?array_keys($expense_category_options):[];$categoryFromGet=(is_scalar($rawCategory)&&!is_bool($rawCategory)&&in_array((string)$rawCategory,$canonicalCategoryKeys,true))?(string)$rawCategory:'';$categoryPreset=$editing?'':($categoryFromGet!==''?$categoryFromGet:($expense_category_preset??''));$categoryValue=(string)$value('expense_category',$categoryPreset);$isSalary=$expense&&$categoryValue==='salaries';$lockedInvoice=$editing&&($finance['transaction_type']??'')==='invoice';
$expenseLinked = $expense && $editing && (!empty($legacy_paid_expense) || !empty($expense_has_settlement_entries));
$preciseRate = $editing && \App\Services\FinanceWebMoney::precise($finance['exchange_rate'] ?? null);
$bookedRate = $preciseRate ? '' : \App\Services\FinanceWebMoney::amount($finance['exchange_rate'] ?? 1);
$rateValue = $lockedInvoice ? $bookedRate : $value('exchange_rate',
    $value('currency', $baseCurrency) === ($finance['currency'] ?? $baseCurrency) ? $bookedRate : '');
$rateHint = $preciseRate ? \App\Services\FinanceWebMoney::rate($finance['exchange_rate']) : '';
$selectedPatient=$patients[0]??null;$patientId=(string)$value('patient_id',$selectedPatient['id']??'');$taxPercent=$finance['tax_percentage']??0;$taxableBase=max(0,(float)($finance['amount']??0)-(float)($finance['discount_amount']??0));if(!$taxPercent&&$taxableBase>0&&!empty($finance['tax_amount']))$taxPercent=round((float)$finance['tax_amount']/$taxableBase*100,2);$amountOriginal=$value('amount_original',$finance['amount_original']??$finance['amount']??'');$expenseStatus=$value('payment_status',$editing?($finance['payment_status']??'pending'):'pending');if($expenseStatus==='overdue')$expenseStatus=(float)($finance['amount_paid']??0)>0?'partial':'pending';
$paymentEditLock = ($editing && !$expense && in_array($finance['transaction_type'] ?? '', \App\Services\ReceiptAllocation::DIRECT_TYPES, true)) ? ($payment_edit_lock ?? null) : null;
$linkedPaymentLocked = $paymentEditLock === 'linked';
$metadataOnlyPayment = $paymentEditLock !== null && !$linkedPaymentLocked;
$editTitle = $lockedInvoice ? 'Finance.internalNote'
    : ($metadataOnlyPayment ? 'ReceiptLink.editDetailsOnly' : 'Finance.editTransaction');
$billAction = empty($purchase) ? 'recordBill' : 'recordPurchase';
$submitLabel = $editing ? ($lockedInvoice ? 'saveInternalNote' : 'updateTransaction')
    : ($isSalary ? 'recordSalary' : ($expense ? $billAction : 'createTransaction'));
$title=$expense?lang('Finance.'.($isSalary&&!$editing?'recordSalary':($editing?'editExpense':$billAction))):($editing?lang($editTitle):($type==='payment'?lang('Finance.recordPaymentLabel'):($type==='invoice'?lang('Studio.issueInvoice'):lang('Finance.createTransaction'))));$back=workflow_cancel($editing?'finance/'.(int)$finance['id']:'finance',$return_to??null);$action=$editing?'finance/'.(int)$finance['id'].'/update':($expense?'finance/expenses/store':'finance/store');
if (!empty($incomeRoute) && !$expense && !$editing) $action .= '?origin=income';
$problems = [];
if ($editing && $expense) {
    $flash = session('validation');
    foreach ([$validation ?? null, $flash] as $validator) {
        if ($validator instanceof \CodeIgniter\Validation\ValidationInterface) {
            $problems = array_merge($problems, $validator->getErrors());
        }
    }
    $problems = array_merge($problems, is_array(session('errors')) ? session('errors') : []);
}
$recovering = $financeRetry || $editDraft || !empty($directRetry) || $problems || ($editing && session('error'));
$cleanZero = static fn($amount): bool => preg_match('/^0+(?:[.]0+)?$/D', (string) $amount) === 1;
$showAdjustments = $recovering || !$cleanZero($value('discount_amount', 0)) || !$cleanZero($value('tax_percentage', $taxPercent));
?>
<div class="money-workspace finance-entry-workspace"><?php if(empty($studioInDialog)): ?><header class="money-heading"><div><h1><?= esc($title) ?></h1><?php if($editing): ?><p><?= esc($finance['transaction_id']??'') ?></p><?php endif; ?></div><?php if ($paymentEditLock === null): ?><a class="button secondary" data-form-cancel href="<?= esc($back,'attr') ?>"><?= esc(lang('Finance.cancel')) ?></a><?php endif ?></header>
<?php if (empty($purchase)): ?><?= view('components/studio_workflow_navigation',['teamEarnings'=>!empty($teamEarnings),'workflowArea'=>'money','can_access_finance_reports'=>$can_access_finance_reports??false]) ?><?php endif; endif ?>
<?php if ($editing && !$expense): ?>
    <?php if (($directRetry['message'] ?? '') === 'Finance.invoiceChangeRejected'): ?>
        <div class="form-notice form-notice--error" role="alert" tabindex="-1" data-native-errors autofocus>
            <a href="#invoiceInternalNote"><?= esc($directRetry['error']) ?></a>
        </div>
    <?php elseif (!empty($directRetry)): ?>
        <?= view('finance/partials/creation_errors', ['rejection'=>$directRetry, 'focusSummary'=>true]) ?>
    <?php endif ?>
<?php elseif (!empty($financeRetry['receipt_return'])): ?>
    <p class="form-notice" role="status"><?= esc(lang('ReceiptHandoff.restored')) ?></p>
<?php elseif ($financeRetry): ?>
    <?= view('finance/partials/creation_errors', ['rejection'=>$financeRetry, 'focusSummary'=>empty($studioInDialog)]) ?>
<?php elseif ($editing && $expense && ($problems || session('error'))): ?>
    <?= view('finance/partials/creation_errors', [
        'rejection'=>['error'=>session('error'), 'errors'=>$problems],
        'focusSummary'=>empty($studioInDialog),
    ]) ?>
<?php elseif (empty($studioInDialog) && session('error')): ?>
    <p class="money-warning" role="alert"><?= esc(session('error')) ?></p>
<?php endif; ?>
<?php if ($linkedPaymentLocked): ?>
    <p class="money-warning" role="status"><?= esc(lang('ReceiptLink.linkedEditLockedNotice')) ?></p>
    <div class="task-actions">
        <a class="button primary" href="<?= esc(workflow_context_url('finance/' . (int) $finance['id'], $return_to ?? null) . '#receipt-links', 'attr') ?>"><?= esc(lang('ReceiptLink.openCorrectionHistory')) ?></a>
        <a class="button secondary" href="<?= esc($back, 'attr') ?>"><?= esc(lang('Finance.cancel')) ?></a>
    </div>
</div>
<?php return; endif ?>
<form class="studio-form finance-entry-form" method="post" action="<?= base_url($action) ?>" enctype="multipart/form-data" <?php if (!$metadataOnlyPayment && !$expenseLinked): ?>data-finance-calc data-provider-split data-base-currency="<?= esc($baseCurrency,'attr') ?>" data-studio-finance-entry<?php endif ?>
<?php if ($editing && !$metadataOnlyPayment && !$expenseLinked): ?> data-booked-amount="<?= esc($finance['amount'], 'attr') ?>" data-booked-total="<?= esc($finance['total_amount'], 'attr') ?>" data-booked-currency="<?= esc($finance['currency'], 'attr') ?>"
    data-booked-original="<?= esc($finance['amount_original'] ?? $finance['amount'], 'attr') ?>"
    data-booked-discount="<?= esc($finance['discount_amount'] ?? 0, 'attr') ?>"
    data-booked-tax="<?= esc($finance['tax_percentage'] ?? 0, 'attr') ?>"
    data-booked-rate="<?= esc($bookedRate, 'attr') ?>"
<?php endif ?>
    <?php if ($editing && !$expense): ?>data-prevent-repeat data-pending-text="<?= esc(lang('Studio.submittingForm'), 'attr') ?>"<?php endif ?>
 <?= $expense&&$editing?'data-expense-edit data-settlement-edit':'' ?> data-unsaved-form<?= empty($studioInDialog) && (!empty($financeRetry['draft']) || !empty($editDraft)) ? ' data-recovered' : '' ?>><?= csrf_field() ?>
<?= view('components/studio_context') ?><?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?>
<?php if (!$editing && empty($stock_receipt)): ?>
<input type="hidden" name="creation_identity" value="1">
<input type="hidden" name="request_key" value="<?= esc($value('request_key', bin2hex(random_bytes(24))), 'attr') ?>">
<?php endif; ?>
<?php if ($editing && $expense && empty($expenseContext)): ?>
<p class="money-warning" role="alert"><?= esc(lang('Finance.settlementConflictHelp')) ?></p>
<?php elseif ($editing && $expense): ?>
<input type="hidden" name="request_key" value="<?= esc($expenseContext['request_key'], 'attr') ?>">
<input type="hidden" name="settlement_revision" value="<?= esc($expenseContext['settlement_revision'], 'attr') ?>">
<p class="form-notice" role="status">
    <?= esc(lang('Finance.financeTransaction')) ?> <bdi><?= esc($expenseContext['transaction_id']) ?></bdi>
    <?php foreach (['total'=>'totalAmount', 'paid'=>'paidToDate', 'due'=>'balanceDue'] as $fact=>$label): ?>
        · <?= esc(lang('Finance.' . $label)) ?> <bdi dir="ltr"><?= esc($expenseContext['facts'][$fact] . ' ' . $expenseContext['currency']) ?></bdi>
    <?php endforeach ?>
</p>
<?php elseif ($editing && !$lockedInvoice): ?>
<input type="hidden" name="parent_version" value="<?= esc($value('parent_version', \App\Services\FinanceSettlementRequestService::parentVersion($finance)), 'attr') ?>">
<?php endif ?>
<?php if($lockedInvoice): ?><p class="money-warning"><?= esc(lang('Finance.invoiceDocumentProtected')) ?></p><fieldset disabled class="finance-entry-locked"><?php endif; ?>
<?php if($metadataOnlyPayment): ?><p class="money-warning" role="status"><?= esc(lang('ReceiptLink.' . \App\Services\ReceiptAllocation::editLockMessageKey($paymentEditLock))) ?></p><?php endif; ?>
<?php if ($expenseLinked): ?>
<input type="hidden" name="expense_notes_only" value="1">
<section class="form-section">
    <p class="form-notice"><?= esc(lang('Finance.expenseHistoryHelp')) ?></p>
    <p>
        <bdi><?= esc($expense_category_options[$finance['expense_category'] ?? ''] ?? lang('Finance.unknown')) ?></bdi>
        <?php if (!empty($finance['counterparty_name'])): ?> · <bdi><?= esc($finance['counterparty_name']) ?></bdi><?php endif ?>
        · <bdi dir="ltr"><?= esc($finance['transaction_date'] ?? lang('Finance.unknown')) ?></bdi>
        · <?= esc(\App\Services\FinanceDocumentSummary::method($finance['settlement_method'] ?? $finance['payment_method'] ?? null)) ?>
    </p>
    <?php foreach (['description'=>'description', 'service_details'=>'serviceDetails'] as $name=>$label): ?>
        <?php if (trim((string) ($finance[$name] ?? '')) !== ''): ?>
            <div class="form-field">
                <label for="entry-<?= $name ?>"><?= esc(lang('Finance.'.$label)) ?></label>
                <textarea id="entry-<?= $name ?>" readonly rows="2"><?= esc($finance[$name]) ?></textarea>
            </div>
        <?php endif ?>
    <?php endforeach ?>
    <div class="form-field">
        <label for="entry-notes"><?= esc(lang('Finance.notes')) ?></label>
        <textarea name="notes" id="entry-notes" rows="4"><?= esc($value('notes')) ?></textarea>
    </div>
    <?php include APPPATH.'Views/finance/partials/bill_attachment.php'; ?>
</section>
<?php elseif($expense): ?>
<?php if (!empty($stock_receipt)): ?>
<input type="hidden" name="stock_receipt" value="<?= (int) $stock_receipt['id'] ?>">
<section class="form-section">
    <h2><?= esc(lang('Finance.receiptBillContext', ['id' => $stock_receipt['id'], 'item' => $stock_receipt['item_name'], 'quantity' => $stock_receipt['quantity_change']])) ?></h2>
    <p><?= esc(lang('Finance.receiptBillHelp')) ?></p>
</section>
<?php endif ?>

<div class="finance-expense-layout"<?= !empty($purchase) ? ' data-purchase' : '' ?>>
<section class="form-section finance-entry-section--identity">
    <header><h2><?= esc($purchase['item_name'] ?? lang('Studio.expenseIdentity')) ?></h2></header>
    <div class="finance-entry-identity">
<?php if (!empty($purchase)): ?>
    <input type="hidden" name="purchase_item" value="<?= (int) $purchase['id'] ?>">
    <input type="hidden" name="purchase_revision" value="<?= esc($purchase_revision,'attr') ?>">
    <div class="form-field">
        <label for="purchaseQuantity"><?= esc(lang('Inventory.receivedQty')) ?> · <?= esc(lang('Inventory.unit' . ucfirst($purchase['unit']))) ?></label>
        <input type="number" name="purchase_quantity" id="purchaseQuantity" min="1" step="1" required
            value="<?= esc($value('purchase_quantity'), 'attr') ?>">
        <output data-unit-preview for="purchaseQuantity amountOriginal" hidden><?= esc(lang('Finance.purchaseUnit')) ?> <bdi dir="ltr"></bdi></output>
    </div>
<?php endif ?>
<?php if (!$editing && empty($stock_receipt) && !empty($employee_request_key)): ?>
    <input type="hidden" name="employee_request_key" value="<?= esc($value('employee_request_key', $employee_request_key), 'attr') ?>">
    <div class="form-field" data-employee-selection <?= $isSalary ? '' : 'hidden' ?>>
        <label for="expense-employee"><?= esc(lang('Finance.employeeOptional')) ?></label>
        <select id="expense-employee" data-studio-local-picker data-placeholder="<?= esc(lang('Finance.employeeUnlinked'), 'attr') ?>" data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>" data-search-empty="<?= esc(lang('Studio.emptyList'), 'attr') ?>" name="employee_id" <?= $isSalary ? '' : 'disabled' ?>>
            <option value=""><?= esc(lang('Finance.employeeUnlinked')) ?></option>
            <?php foreach ($employee_options as $employee): ?>
                <option value="<?= esc($employee['employee_id'], 'attr') ?>" <?= (string) $value('employee_id', $selected_employee ?? '') === (string) $employee['employee_id'] ? 'selected' : '' ?>><?= esc($employee['display_name'] . ' · ' . $employee['reference_code']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
<?php endif ?>
<input type="hidden" name="transaction_type" value="expense">
<?php if (!empty($purchase)): ?>
<input type="hidden" name="expense_category" value="inventory_purchase">
<?php else: ?>
<div class="form-field"><label for="expense-category"><?= esc(lang('Finance.expenseCategoryRequired')) ?></label><select name="expense_category" id="expense-category" required><option value=""><?= esc(lang('Finance.selectCategory')) ?></option><?php foreach($expense_category_options??[] as $key=>$label): ?><option value="<?= esc($key,'attr') ?>" <?= $categoryValue===$key?'selected':'' ?>><?= esc($label) ?></option><?php endforeach; ?></select>
<?php if (!empty($studioInDialog) && !empty($salaryFullPage)): ?>
    <a class="button secondary" href="<?= esc($salaryFullPage, 'attr') ?>"><?= esc(lang('Finance.recordSalary')) ?></a>
<?php endif ?>
</div>
<?php endif ?>
<?php $supplierRequired = !empty($purchase) || !empty($stock_receipt);
$supplierPrompt = lang($supplierRequired ? 'Finance.creationFields.supplier_id' : 'Finance.selectSupplierOptional'); ?>
<div class="form-field finance-optional-supplier-field"><label for="expenseSupplierSelect"><?= esc(lang($supplierRequired ? 'Finance.purchaseSupplier' : 'Finance.linkedSupplierOptional')) ?></label><select name="supplier_id" id="expenseSupplierSelect" data-studio-local-picker data-placeholder="<?= esc($supplierPrompt, 'attr') ?>" data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>" data-search-empty="<?= esc(lang('Studio.emptyList'), 'attr') ?>" <?= $supplierRequired ? 'required' : '' ?>><option value=""><?= esc($supplierPrompt) ?></option><?php foreach($supplier_directory??[] as $supplier): ?><option value="<?= (int)$supplier['id'] ?>" <?= (string)$value('supplier_id',$selected_supplier_id??'')===(string)$supplier['id']?'selected':'' ?>><?= esc($supplier['name']) ?></option><?php endforeach; ?></select><?php if (!$supplierRequired): ?><small class="form-help"><?= esc(lang('Finance.linkedSupplierHelp')) ?></small><?php endif ?></div>
<?php if (empty($purchase)): ?>
<div class="form-field"><label for="expenseCounterpartyInput" id="expenseCounterpartyLabel" data-label-payee="<?= esc(lang('Finance.payeeVendorRequired'),'attr') ?>" data-label-salary="<?= esc(lang('Finance.staffPayeeRequired'),'attr') ?>"><?= esc($isSalary?lang('Finance.staffPayeeRequired'):lang('Finance.payeeVendorRequired')) ?></label><input type="text" name="counterparty_name" id="expenseCounterpartyInput" value="<?= esc($value('counterparty_name'),'attr') ?>" <?= $editing && trim((string)($finance['counterparty_name'] ?? '')) === '' && !$isSalary ? '' : 'required' ?> maxlength="150" placeholder="<?= esc($isSalary?lang('Finance.staffPayeePlaceholder'):lang('Finance.payeeVendorPlaceholder'),'attr') ?>" data-placeholder-payee="<?= esc(lang('Finance.payeeVendorPlaceholder'),'attr') ?>" data-placeholder-salary="<?= esc(lang('Finance.staffPayeePlaceholder'),'attr') ?>" aria-describedby="expensePayeeHelp"><small class="form-help" id="expensePayeeHelp"><?= $isSalary?esc(lang('Finance.staffPayeeHelp')):'' ?></small></div>
<?php endif ?>
</div></section>
<aside class="finance-expense-aside">
<section class="form-section finance-entry-section--amount"><div class="finance-entry-value-fields"><div class="form-field finance-entry-original"><label for="amountOriginal"><?= esc(lang(!empty($purchase) ? 'Finance.purchaseAmount' : 'Finance.amountOriginalRequired')) ?></label><input type="number" name="amount_original" id="amountOriginal" value="<?= esc($amountOriginal,'attr') ?>" step="0.01" min="0.01" required></div><div class="form-field"><label for="currencySelect"><?= esc(lang('Finance.currencyRequired')) ?></label><select name="currency" id="currencySelect" required><?php foreach($currency_options??[$baseCurrency] as $currency): ?><option value="<?= esc($currency,'attr') ?>" <?= $value('currency',$baseCurrency)===$currency?'selected':'' ?>><?= esc($currency) ?></option><?php endforeach; ?></select></div><div class="form-field" data-exchange-rate-field><label for="exchangeRate"><?= esc(lang('Finance.exchangeRateRequired')) ?></label><input type="number" name="exchange_rate" id="exchangeRate" value="<?= esc($rateValue,'attr') ?>" step="0.01" min="0.01" <?php if ($preciseRate): ?>placeholder="<?= esc($rateHint, 'attr') ?>"<?php endif ?>><?php if ($preciseRate): ?><small><?= esc($rateHint . ' · ' . lang('Finance.' . ($lockedInvoice ? 'roundedBookedRate' : 'retainBookedRate'))) ?></small><?php endif ?><small><?= esc(lang('Finance.exchangeRateHelp').' '.$baseCurrency) ?></small></div><div class="form-field" data-finance-converted-field><label for="amountConverted"><?= esc(lang('Finance.convertedAmount').' · '.$baseCurrency) ?></label><input id="amountConverted" data-finance-converted readonly value="0.00" ></div></div><details class="finance-entry-details"<?= $showAdjustments ? ' open' : '' ?>><summary><?= esc(lang('Studio.amountAdjustments')) ?></summary><div class="form-grid"><?php foreach(['discount_amount'=>['discountAmount','discountAmount',0],'tax_percentage'=>['taxPercentage','taxPercentage',$taxPercent]] as $name=>[$id,$label,$default]): ?><div class="form-field"><label for="<?= $id ?>"><?= esc(lang('Finance.'.$label)) ?></label><input type="number" name="<?= $name ?>" id="<?= $id ?>" step="0.01" min="0" <?= $name==='tax_percentage'?'max="100"':'' ?> value="<?= esc($value($name,$default),'attr') ?>"></div><?php endforeach; ?></div></details><div class="finance-entry-total form-field"><label for="totalAmountLive"><?= esc(lang('Finance.total').' · '.$baseCurrency) ?></label><input readonly id="totalAmountLive" data-finance-total value="0.00" ></div></section>
<section class="form-section finance-entry-section--settlement"><div class="form-grid finance-entry-settlement"><div class="form-field"><label for="entry-payment-status"><?= esc(lang('Finance.paymentStatusRequired')) ?></label><select name="payment_status" id="entry-payment-status" data-expense-payment-status required><?php foreach(['pending'=>'unpaid','partial'=>'partial','paid'=>'paid'] as $key=>$label): ?><option value="<?= $key ?>" <?= $expenseStatus===$key?'selected':'' ?>><?= esc(lang('Finance.'.$label)) ?></option><?php endforeach; ?></select></div><div class="form-field" data-expense-paid-amount><label for="entry-amount-paid"><?= esc(lang('Finance.amountPaidNow')) ?> (<?= esc($baseCurrency) ?>)</label><input type="number" name="amount_paid" id="entry-amount-paid" step="0.01" min="0" value="<?= esc($value('amount_paid',$editing?0:''),'attr') ?>"></div></div>
<div class="form-field"><label for="paymentMethod"><?= esc(lang('Finance.paymentMethod')) ?></label><select name="payment_method" id="paymentMethod" aria-describedby="expensePaymentMethodHelp"><option value=""><?= esc(lang('Finance.selectMethod')) ?></option><?php foreach(['cash'=>'cash','card'=>'card','bank_transfer'=>'bankTransfer','check'=>'check','other'=>'other'] as $key=>$label): ?><option value="<?= $key ?>" <?= $value('payment_method')===$key?'selected':'' ?>><?= esc(lang('Finance.'.$label)) ?></option><?php endforeach; ?></select><small class="form-help" id="expensePaymentMethodHelp" data-expense-method-help data-help-pending="<?= esc(lang('Finance.expensePendingMethodHelp'),'attr') ?>" data-help-paid="<?= esc(lang('Finance.expensePaidMethodHelp'),'attr') ?>" data-help-partial="<?= esc(lang('Finance.expensePartialMethodHelp'),'attr') ?>"><?= esc(lang('Finance.'.match($expenseStatus){'pending'=>'expensePendingMethodHelp','partial'=>'expensePartialMethodHelp',default=>'expensePaidMethodHelp'})) ?></small></div>
<div class="form-field" id="expenseLiquidityAccountField"><label for="expenseLiquidityAccount"><?= esc(lang('Finance.paidFromAccount')) ?></label><select name="liquidity_account" id="expenseLiquidityAccount"><option value=""><?= esc(lang('Finance.selectAccount')) ?></option><?php foreach($liquidity_account_options??[] as $key=>$label): ?><option value="<?= esc($key,'attr') ?>" <?= $value('liquidity_account')===$key?'selected':'' ?>><?= esc($label) ?></option><?php endforeach; ?></select>
<?php include APPPATH.'Views/finance/partials/expense_funding.php'; ?>
</div><p class="money-context-note" data-expense-settlement-hint><?= esc(lang('Finance.expenseSettlementGuidance')) ?></p></section>
<?php if (empty($purchase)): ?><?php include APPPATH.'Views/finance/partials/bill_attachment.php'; ?><?php endif ?>
</aside>
<section class="form-section finance-entry-section--dates"><header><h2><?= esc(lang('Studio.effectiveDates')) ?></h2></header><div class="finance-entry-dates"><?php foreach(['transaction_date'=>'transactionDate','paid_date'=>'paymentDate','due_date'=>'dueDate'] as $name=>$label):$default=$name==='due_date'?'':($editing?($finance[$name]??($name==='transaction_date'?($finance['paid_date']??date('Y-m-d')):'')):(($name==='paid_date' && empty($purchase))?'':date('Y-m-d'))); ?><div class="form-field" <?= $name==='paid_date'?'data-finance-paid-date-field':($name==='due_date'?'data-finance-due-date-field':'') ?>><label for="entry-<?= $name ?>"><?= esc(lang('Finance.'.$label)) ?></label><input type="date" name="<?= $name ?>" id="entry-<?= $name ?>" value="<?= esc($value($name,$default),'attr') ?>" dir="ltr"></div><?php endforeach; ?></div></section>
<?php if (!empty($purchase)): ?>
<details class="form-section finance-entry-section--details" <?= $financeRetry ? 'open' : '' ?>>
    <summary><?= esc(lang('Studio.optionalDetails')) ?></summary>
    <?php include APPPATH.'Views/finance/partials/bill_attachment.php'; ?>
<?php endif ?>
<section class="form-section finance-entry-section--details"><header><h2><?= esc(lang('Studio.recordDetails')) ?></h2></header><div class="finance-entry-description"><div class="form-field"><label for="entry-description"><?= esc(lang('Finance.description')) ?></label><textarea name="description" id="entry-description" rows="3"><?= esc($value('description')) ?></textarea></div></div>
<?php if (empty($purchase)): ?>
    <details class="finance-entry-details"<?= $recovering || (string) $value('service_details') !== '' ? ' open' : '' ?>>
        <summary><?= esc(lang('Finance.serviceDetails')) ?></summary>
<?php endif ?>
        <div class="form-field">
            <label for="entry-service_details"><?= esc(lang('Finance.serviceDetails')) ?></label>
            <textarea name="service_details" id="entry-service_details" rows="3"><?= esc($value('service_details')) ?></textarea>
        </div>
<?php if (empty($purchase)): ?></details><?php endif ?>
<div class="form-field">
    <label for="entry-notes"><?= esc(lang('Finance.notes')) ?></label>
    <textarea name="notes" id="entry-notes" rows="3"><?= esc($value('notes')) ?></textarea>
</div>
</section>
<?php if (!empty($purchase)): ?></details><?php endif ?>
</div>
<?php else: ?>
<?php if ($metadataOnlyPayment): ?>
<p class="form-notice">
    <bdi><?= esc(trim(($selectedPatient['first_name'] ?? '') . ' ' . ($selectedPatient['last_name'] ?? ''))) ?></bdi>
    · <?= esc(lang('Finance.' . $finance['transaction_type'])) ?>
    · <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($finance['amount_original'] ?? null, $finance['currency'] ?? null)) ?></bdi>
    · <bdi dir="ltr"><?= esc($finance['transaction_date'] ?? lang('Finance.unknown')) ?></bdi>
</p>
<?php else: ?>
<div class="finance-entry-layout"><div class="finance-entry-main">
<section class="form-section finance-entry-section--identity">
    <header><h2><?= esc(lang('Studio.patientIdentity')) ?></h2></header>
    <div class="finance-entry-identity">
        <div class="form-field finance-entry-patient">
            <label for="patientSelect"><?= esc(lang('Finance.patientRequired')) ?></label>
            <select <?= $metadataOnlyPayment ? 'disabled' : 'name="patient_id" required' ?> id="patientSelect" data-studio-patient-picker data-show-patient-code
                    data-no-phone="<?= esc(lang('UI.patientNoPhone'), 'attr') ?>" data-url="<?= base_url('api/search/patients') ?>"
                    data-placeholder="<?= esc(lang('Finance.searchPatientsPlaceholder'), 'attr') ?>"
                    data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>"
                    data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
                    data-search-failed="<?= esc(lang('Studio.searchFail'), 'attr') ?>">
                <option value=""><?= esc(lang('Finance.selectPatient')) ?></option>
                <?php if ($patientId !== ''):
                    $patientLabel = (string) ($selectedPatient['id'] ?? '') === $patientId
                        ? implode(' · ', array_filter([
                            trim(($selectedPatient['first_name'] ?? '') . ' ' . ($selectedPatient['last_name'] ?? '')),
                            $selectedPatient['phone'] ?? '', $selectedPatient['patient_id'] ?? '#' . $patientId,
                        ]))
                        : lang('Studio.patientNumber', ['id' => $patientId]);
                ?>
                    <option value="<?= esc($patientId, 'attr') ?>" selected><?= esc($patientLabel) ?></option>
                <?php endif ?>
            </select>
        </div>
        <div class="form-field">
            <label for="entry-type"><?= esc(lang('Finance.transactionTypeRequired')) ?></label>
            <?php if ($editing): ?>
                <input type="hidden" name="transaction_type" value="<?= esc($type, 'attr') ?>">
                <input id="entry-type" readonly value="<?= esc(lang('Finance.' . $type), 'attr') ?>">
            <?php else: ?>
                <select name="transaction_type" id="entry-type" required>
                    <option value=""><?= esc(lang('Finance.selectType')) ?></option>
                    <?php foreach (['payment', 'invoice', 'adjustment'] as $key): ?>
                        <option value="<?= $key ?>" <?= $type === $key ? 'selected' : '' ?>><?= esc(lang('Finance.' . $key)) ?></option>
                    <?php endforeach ?>
                </select>
            <?php endif ?>
        </div>
    </div>
</section>
<?php if(!$editing): ?><?= view('finance/partials/studio_charge_picker',['clinical_charge_lines'=>$clinical_charge_lines??[],'picker'=>$picker,'patientId'=>$patientId,'return_to'=>$return_to??null,'is_rtl'=>$is_rtl??false]) ?><?php endif; ?>
<?php endif ?>
<section class="form-section finance-entry-section--details"><div class="form-field"><label for="entry-service"><?= esc(lang($metadataOnlyPayment ? 'Finance.serviceTypeLabel' : 'Finance.serviceTypeRequired')) ?></label><select name="service_type" id="entry-service"<?= $metadataOnlyPayment ? '' : ' required' ?>><option value=""><?= esc(lang('Finance.selectServiceType')) ?></option><?php foreach(['consultation','treatment','medication','procedure','other'] as $key): ?><option value="<?= $key ?>" <?= $value('service_type')===$key?'selected':'' ?>><?= esc(lang('Finance.'.$key)) ?></option><?php endforeach; ?></select></div><details class="finance-entry-details" <?= $editing || $financeRetry || $value('description') || $value('service_details') || $value('notes') || $value('examination_id') ? 'open' : '' ?>><summary><?= esc(lang('Finance.description').' · '.lang('Finance.optionalDetails')) ?></summary><div class="finance-entry-detail-fields"><div class="form-field"><label for="entry-description"><?= esc(lang('Finance.description')) ?></label><textarea name="description" id="entry-description" rows="3"><?= esc($value('description')) ?></textarea></div><div class="form-field"><label for="examinationSelect"><?= esc(lang('Finance.examination')) ?></label><?php if (!$metadataOnlyPayment): ?><div class="finance-exam-search"><input type="search" data-exam-search<?= $metadataOnlyPayment ? ' disabled' : '' ?> placeholder="<?= esc(lang('Finance.searchExaminationsPlaceholder'),'attr') ?>" aria-label="<?= esc(lang('Finance.searchExaminationsPlaceholder'),'attr') ?>"><button type="button" class="button secondary" data-exam-find<?= $metadataOnlyPayment ? ' disabled' : '' ?>><?= esc(lang('Finance.search')) ?></button></div><?php endif ?><select <?= $metadataOnlyPayment ? 'disabled' : 'name="examination_id"' ?> id="examinationSelect" data-url="<?= base_url('api/search/examinations') ?>"><option value=""><?= esc(lang('Finance.selectExaminationOptional')) ?></option><?php foreach($examinations??[] as $exam): ?><option value="<?= (int)$exam['id'] ?>" <?= (string)$value('examination_id')===(string)$exam['id']?'selected':'' ?>><?= esc(($exam['examination_id']??'#'.$exam['id']).' · '.($exam['examination_date']??'')) ?></option><?php endforeach; ?><?php if(!$metadataOnlyPayment&&$value('examination_id')&&!in_array((string)$value('examination_id'),array_map(static fn($e)=>(string)$e['id'],$examinations??[]),true)): ?><option value="<?= esc($value('examination_id'),'attr') ?>" selected>#<?= esc($value('examination_id')) ?></option><?php endif; ?></select><p data-exam-feedback role="status"></p><div class="finance-exam-pages"><button type="button" class="button secondary" data-exam-prev hidden<?= $metadataOnlyPayment ? ' disabled' : '' ?>><?= esc(lang('Finance.previous')) ?></button><button type="button" class="button secondary" data-exam-next hidden<?= $metadataOnlyPayment ? ' disabled' : '' ?>><?= esc(lang('Finance.next')) ?></button></div></div><?php foreach(['service_details'=>'serviceDetails','notes'=>'notes'] as $name=>$key): ?><div class="form-field"><label for="entry-<?= $name ?>"><?= esc(lang('Finance.'.$key)) ?></label><textarea name="<?= $name ?>" id="entry-<?= $name ?>" rows="3"><?= esc($value($name)) ?></textarea></div><?php endforeach; ?></div></details></section>
<?php if (!$metadataOnlyPayment): ?>
<section class="form-section finance-entry-section--dates"><header><h2><?= esc(lang('Studio.effectiveDates')) ?></h2></header><div class="finance-entry-dates"><?php foreach(['transaction_date'=>'transactionDate','paid_date'=>'paymentDate','due_date'=>'dueDate'] as $name=>$label):$default=$name==='due_date'?'':($editing?($finance[$name]??($name==='transaction_date'?($finance['paid_date']??date('Y-m-d')):'')):date('Y-m-d')); ?><div class="form-field" <?= $name==='paid_date'?'data-finance-paid-date-field':($name==='due_date'?'data-finance-due-date-field':'') ?>><label for="entry-<?= $name ?>"><?= esc(lang('Finance.'.$label)) ?></label><input type="date" <?= $metadataOnlyPayment ? 'disabled' : 'name="' . $name . '"' ?> id="entry-<?= $name ?>" value="<?= esc($value($name,$default),'attr') ?>" dir="ltr"></div><?php endforeach; ?></div></section>
<?php if (!empty($canAllocateProvider)): ?>
<?= view('finance/partials/studio_provider_allocations',['providerDraft'=>$picker ? \App\Services\ProviderAllocationInput::restoredCreateDraft($picker, $financeRetry) : ($lockedInvoice ? [] : $directDraft),'commission_review'=>!$editing && !empty($commission_review),'versionedEdit'=>$editing && !$lockedInvoice,'clinic_providers'=>$clinic_providers??[],'provider_payouts'=>$provider_payouts??[],'is_rtl'=>$is_rtl??false,'base_currency'=>$baseCurrency]) ?>
<?php endif ?>
</div><aside class="finance-entry-amount"><section class="form-section finance-entry-section--amount"><div class="finance-entry-value-fields"><div class="form-field finance-entry-original"><label for="amountOriginal"><?= esc(lang('Finance.amountOriginalRequired')) ?></label><input type="number" <?= $metadataOnlyPayment ? 'disabled' : 'name="amount_original"' ?> id="amountOriginal" value="<?= esc($amountOriginal,'attr') ?>" step="0.01" min="0" <?= !empty($picker['blocked']) || $metadataOnlyPayment ? '' : 'required' ?>></div><div class="form-field"><label for="currencySelect"><?= esc(lang('Finance.currencyRequired')) ?></label><select <?= $metadataOnlyPayment ? 'disabled' : 'name="currency" required' ?> id="currencySelect"><?php foreach($currency_options??[$baseCurrency] as $currency): ?><option value="<?= esc($currency,'attr') ?>" <?= $value('currency',$baseCurrency)===$currency?'selected':'' ?>><?= esc($currency) ?></option><?php endforeach; ?></select></div><div class="form-field" data-exchange-rate-field><label for="exchangeRate"><?= esc(lang('Finance.exchangeRateRequired')) ?></label><input type="number" <?= $metadataOnlyPayment ? 'disabled' : 'name="exchange_rate"' ?> id="exchangeRate" value="<?= esc($rateValue,'attr') ?>" step="0.01" min="0.01" <?php if ($preciseRate): ?>placeholder="<?= esc($rateHint, 'attr') ?>"<?php endif ?>><?php if ($preciseRate): ?><small><?= esc($rateHint . ' · ' . lang('Finance.' . ($lockedInvoice ? 'roundedBookedRate' : 'retainBookedRate'))) ?></small><?php endif ?><small><?= esc(lang('Finance.exchangeRateHelp').' '.$baseCurrency) ?></small></div><div class="form-field" data-finance-converted-field><label for="amountConverted"><?= esc(lang('Finance.convertedAmount').' · '.$baseCurrency) ?></label><input id="amountConverted" data-finance-converted readonly value="0.00"></div></div><details class="finance-entry-details" <?= $showAdjustments || $lockedInvoice ? 'open' : '' ?>><summary><?= esc(lang('Studio.amountAdjustments')) ?></summary><div class="form-grid"><?php foreach(['discount_amount'=>['discountAmount','discountAmount',0],'tax_percentage'=>['taxPercentage','taxPercentage',$taxPercent]] as $name=>[$id,$label,$default]): ?><div class="form-field"><label for="<?= $id ?>"><?= esc(lang('Finance.'.($name === 'discount_amount' && !$editing ? 'discount' : $label))) ?></label>
<?php if ($name === 'discount_amount' && !$editing): ?>
    <?= view('finance/partials/discount_mode', ['invoice'=>$type === 'invoice', 'unit'=>$baseCurrency, 'mode'=>$value('discount_mode')]) ?>
<?php endif ?>
<input type="number" <?= $metadataOnlyPayment ? 'disabled' : 'name="' . $name . '"' ?> id="<?= $id ?>" step="0.01" min="0" <?= $name === 'tax_percentage' || (!$editing && $value('discount_mode') === 'percent') ? 'max="100"' : '' ?> value="<?= esc($value($name,$default),'attr') ?>"></div><?php endforeach; ?></div></details><div class="finance-entry-total form-field"><label for="totalAmountLive"><?= esc(lang('Finance.total').' · '.$baseCurrency) ?></label><input readonly id="totalAmountLive" data-finance-total value="0.00"></div></section>
<?php if(!$editing&&!empty($can_initial_receipt)): ?><fieldset class="form-section" data-initial-receipt-section><input type="hidden" name="checkout_request_key" value="<?= esc($value('checkout_request_key',$checkout_request_key??''),'attr') ?>">
<?php if (!empty($can_checkout_credit)): ?>
    <div data-credit-offer="<?= site_url('finance/checkout-credit') ?>" hidden
         data-draft="<?= esc(json_encode($picker['blocked'] ? [] : $value('credit_amounts', [])), 'attr') ?>"
         data-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>" data-failed="<?= esc(lang('Finance.creditLoadFailed'), 'attr') ?>"
         data-submit="<?= esc(lang('Finance.issueWithCredit'), 'attr') ?>" data-error="<?= esc(lang('Finance.invalidPaymentAmount'), 'attr') ?>">
        <span role="status"></span>
        <button type="button" class="button secondary" hidden><?= esc(lang('Studio.retry')) ?></button>
        <label class="finance-inline-check" hidden><input type="checkbox" data-use-credit>
            <span><?= esc(lang('ReceiptLink.applyCredit')) ?> · <bdi dir="ltr"></bdi></span>
        </label>
        <fieldset hidden disabled>
            <legend><?= esc(lang('ReceiptLink.creditProposal')) ?> · <?= esc($baseCurrency) ?></legend>
            <p><?= esc(lang('ReceiptLink.creditChoose')) ?></p>
            <p data-credit-limit hidden><?= esc(lang('ReceiptLink.creditLimit')) ?></p>
            <div class="form-grid" data-credit-rows></div>
            <input type="hidden" name="initial_credit[unit]" value="<?= esc($baseCurrency,'attr') ?>">
            <input type="hidden" name="initial_credit[total]">
            <input type="hidden" name="initial_credit[used]">
            <output aria-live="polite"><?= esc(lang('ReceiptLink.creditUsed')) ?> <bdi dir="ltr"></bdi> ·
                <?= esc(lang('ReceiptLink.creditDue')) ?> <bdi dir="ltr"></bdi></output>
            <label class="finance-inline-check"><input type="checkbox" name="initial_credit[confirm]" value="1" required>
                <span><?= esc(lang('Finance.creditConfirm')) ?></span>
            </label>
        </fieldset>
    </div>
<?php endif ?>
<label class="finance-inline-check"><input type="checkbox" name="initial_receipt" value="1" data-initial-receipt <?= $value('initial_receipt')==='1'?'checked':'' ?>><span><?= esc(lang('Finance.checkoutTitle')) ?></span></label><div class="form-field" data-receipt-detail><label for="initialPaymentAmount"><?= esc(lang('Finance.checkoutAmount')) ?> · <bdi data-receipt-unit></bdi></label><input type="number" id="initialPaymentAmount" name="initial_payment_amount" min="0.01" step="0.01" data-initial-payment-amount value="<?= esc($value('initial_payment_amount'),'attr') ?>">
<output data-checkout-balance data-error="<?= esc(lang('Finance.invalidPaymentAmount'),'attr') ?>" aria-live="polite" data-label="<?= esc(lang('Finance.balanceDue'),'attr') ?>"></output>
<p class="form-help"><?= esc(lang('Finance.checkoutHelp')) ?></p></div>
</fieldset><?php endif; ?>
<section class="form-section finance-entry-section--settlement"><div class="form-field"><label for="paymentMethod" <?= $editing ? '' : 'data-method-label' ?> data-method="<?= esc(lang('Finance.paymentMethod'),'attr') ?>" data-expected="<?= esc(lang('Finance.expectedMethod'),'attr') ?>"><?= esc(lang('Finance.paymentMethod')) ?></label><select <?= $metadataOnlyPayment ? 'disabled' : 'name="payment_method"' ?> id="paymentMethod" <?= !$editing && !$metadataOnlyPayment ? 'required' : '' ?>><option value=""><?= esc(lang('Finance.selectMethod')) ?></option><?php foreach(['cash'=>'cash','card'=>'card','bank_transfer'=>'bankTransfer','check'=>'check','other'=>'other'] as $key=>$label): ?><option value="<?= $key ?>" <?= $value('payment_method')===$key?'selected':'' ?>><?= esc(lang('Finance.'.$label)) ?></option><?php endforeach; ?></select></div><div data-check-scan-field class="form-field finance-entry-attachment"><label for="checkScanInput"><?= esc(lang('Finance.checkScanOptional')) ?></label><?php if(!empty($check_attachment)): ?><a href="<?= base_url('file/download/'.(int)$check_attachment['id']) ?>" target="_blank" rel="noopener"><?= esc($check_attachment['original_name']??lang('Finance.download')) ?></a><?php endif; ?><input type="file" <?= $metadataOnlyPayment ? 'disabled' : 'name="check_scan"' ?> id="checkScanInput" accept=".pdf,.jpg,.jpeg,.png"><span data-check-scan-name></span></div></section>
<?php if (!$editing): ?>
    <?= view('finance/partials/receipt_handoff', [
        'isPayment' => $type === 'payment',
        'receiptPatientId' => $patientId,
        'canReceiveInvoicePayment' => !empty($canReceiveInvoicePayment),
        'offerAllocation' => !empty($receipt_corrections_enabled),
        'paymentDraft' => $financeRetry['draft'] ?? [],
        'receiptReturned' => !empty($financeRetry['receipt_return']),
    ]) ?>
<?php endif ?>
<?php if (!$editing): ?><p class="money-context-note" data-invoice-only <?= $type === 'invoice' ? '' : 'hidden' ?>><?= esc(lang('Finance.invoiceCreatesBalance')) ?></p><?php endif ?>
</aside></div>
<?php endif ?>
<?php endif; ?>
<?php if($lockedInvoice): ?></fieldset><section class="form-section"><header><h2><?= esc(lang('Finance.internalNote')) ?></h2><p><?= esc(lang('Finance.internalNoteHelp')) ?></p></header><div class="form-field"><label for="invoiceInternalNote"><?= esc(lang('Finance.internalNote')) ?></label><textarea id="invoiceInternalNote" name="internal_note" rows="3" maxlength="5000"><?= esc($editDraft['internal_note'] ?? '') ?></textarea></div></section><?php endif; ?>
<?php if(empty($studioInDialog)): ?><footer class="finance-entry-footer task-actions">
<button type="submit" class="button primary" data-entry-submit<?php if ($submitLabel === 'createTransaction'): ?>
    data-checkout-label="<?= esc(lang('Finance.issueAndCollect'),'attr') ?>" data-invoice-label="<?= esc(lang('Finance.createInvoice'),'attr') ?>" data-payment-label="<?= esc(lang('Finance.recordPaymentLabel'),'attr') ?>"<?php endif ?><?= ($editing && $expense && empty($expenseContext)) ? ' disabled' : '' ?>><?= esc(lang('Finance.' . $submitLabel)) ?></button>
<a class="button secondary" data-form-cancel href="<?= esc($back,'attr') ?>"><?= esc(lang('Finance.cancel')) ?></a>
</footer><?php endif ?></form>
<dialog id="form-discard-dialog" class="help-dialog" aria-labelledby="discard-title"><header><div><h2 id="discard-title"><?= esc(lang('Studio.discardTitle')) ?></h2><p><?= esc(lang('Studio.discardHelp')) ?></p></div><button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="discard-actions"><button class="button secondary" type="button" data-discard-stay><?= esc(lang('Studio.keepEditing')) ?></button><button class="button primary" type="button" data-discard-confirm><?= esc(lang('Studio.discardChanges')) ?></button></div></dialog>
<script type="application/json" id="finance-entry-labels"><?= json_encode(['loading'=>lang('Studio.loadingList'),'failed'=>lang('Studio.searchFail'),'empty'=>lang('Studio.searchEmpty'),'staffPayee'=>lang('Finance.staffPayeeRequired'),'vendorPayee'=>lang('Finance.payeeVendorRequired'),'staffPayeePlaceholder'=>lang('Finance.staffPayeePlaceholder'),'vendorPayeePlaceholder'=>lang('Finance.payeeVendorPlaceholder'),'staffPayeeHelp'=>lang('Finance.staffPayeeHelp'),'settlementGuidance'=>lang('Finance.expenseSettlementGuidance'),'pendingMethodHelp'=>lang('Finance.expensePendingMethodHelp'),'paidMethodHelp'=>lang('Finance.expensePaidMethodHelp'),'partialMethodHelp'=>lang('Finance.expensePartialMethodHelp'),'salarySubmit'=>lang('Finance.recordSalary'),'expenseSubmit'=>lang('Finance.'.$billAction),'salaryTitle'=>lang('Finance.recordSalary'),'expenseTitle'=>lang('Finance.'.$billAction)],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script></div>
