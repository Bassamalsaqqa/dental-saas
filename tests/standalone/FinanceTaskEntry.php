<?php
// php -n tests/standalone/FinanceTaskEntry.php — synthetic views only, no CI bootstrap or storage.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require_once APPPATH.'Libraries/StudioContext.php';
require_once APPPATH.'Libraries/ImpersonationVisit.php';
require_once APPPATH.'Libraries/FormRetry.php';
require APPPATH . 'Helpers/navigation_helper.php';
foreach (['ExpenseCorrection', 'FinanceTreasuryService', 'StandaloneReceiptProjection', 'ReceiptDraft', 'NavigationService', 'FinanceWebMoney', 'InvoicePickerState', 'ClinicalChargeLineService',
    'ProviderAllocationInput', 'FinanceDocumentSummary', 'ProviderCurrencySummary',
    'InvoiceCorrectionMoney', 'FinanceTransferService', 'ClinicSchedulingSettings'] as $class) {
    require APPPATH . "Services/$class.php";
}
set_error_handler(static fn($level, $message) => throw new ErrorException($message));
function check($ok, $case) {
    if (!$ok) throw new RuntimeException($GLOBALS['locale'] . ' ' . $case);
}
function helper() {}
function asset_version() { return 'fixture'; }
function csrf_field() { return '<input type="hidden" name="csrf" value="synthetic">'; }
function base_url($path = '') { return '/' . $path; }
function site_url($path) { return base_url($path); }
function formatDate($date) { return $date; }
function formatCurrency($amount) { return number_format($amount, 2) . ' ILS'; }
function getCurrencySymbol() { return 'ILS'; }
function esc($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function lang($key, $args = []) {
    static $labels = [];
    $locale = $GLOBALS['locale'];
    [$group, $name] = explode('.', $key, 2);
    $labels[$locale][$group] ??= require APPPATH . "Language/$locale/$group.php";
    $text = $labels[$locale][$group][$name] ?? $key;
    if ($text === $key && str_contains($name, '.')) {
        [$section, $field] = explode('.', $name, 2);
        $text = $labels[$locale][$group][$section][$field] ?? $key;
    }
    foreach ($args as $field => $value) $text = str_replace('{' . $field . '}', (string) $value, $text);
    return $text;
}
function config() { return (object) ['enabled' => false]; }
function has_permission($module, $action) { return in_array("$module:$action", $GLOBALS['grants'], true); }
function old($key, $default = '') { return $GLOBALS['post'][$key] ?? $default; }
function session($key = null) {
    if ($key === 'active_clinic_id') return 7;
    if ($key === 'user_id') return 42;
    if ($key === '_ci_old_input') return ['post' => $GLOBALS['post']];
    if ($key !== null && isset($GLOBALS['flash']) && array_key_exists($key, $GLOBALS['flash'])) return $GLOBALS['flash'][$key];
    if ($key !== null) return null;
    return new class {
        function get() { return null; }
        function getFlashdata() { return null; }
    };
}
function service($name) {
    if ($name === 'navigation') return new App\Services\NavigationService();
    if ($name !== 'request') throw new RuntimeException('Unexpected service');
    return new class {
        function getGet($key) { return $GLOBALS['query'][$key] ?? null; }
        function getUri() { return $this; }
        function getPath() { return 'finance'; }
    };
}
class FinanceTaskView {
    function __construct(private array $data) {}
    function getData() { return $this->data; }
    function extend() {}
    function section() {}
    function endSection() {}
    function render($name) {
        extract($this->data);
        ob_start();
        try { include APPPATH . "Views/$name.php"; return ob_get_contents(); }
        finally { ob_end_clean(); }
    }
}
function view($name, $data = []) { return (new FinanceTaskView($data))->render($name); }

foreach (['en', 'ar'] as $locale) {
    $post = $query = [];
    $data = ['base_currency' => 'ILS', 'clinic_today'=>'2026-12-26', 'locale' => $locale, 'is_rtl' => $locale === 'ar',
        'expense_category_options' => ['salaries' => 'Salary', 'laboratory' => lang('Finance.expenseCategory.laboratory'), 'inventory_purchase'=>'Purchase']];
    $grants = ['finance:view'];
    $viewer = view('finance/index', $data);
    check(!str_contains($viewer, 'finance-create-dialog') && !str_contains($viewer, 'category=salaries'), 'view only');

    check(!str_contains($viewer, '#refund-source'), 'viewers cannot start a refund');
    $context = 'name="rendered_context" value="' . App\Libraries\StudioContext::marker() . '"';
    $post = ['source_modal' => 'studio_finance_transaction', 'transaction_type' => 'payment', 'patient_id' => '73',
        'rendered_context' => 'obsolete'];
    foreach ([['finance:view'], ['finance:edit'], ['finance:view', 'finance:edit']] as $permissions) {
        $grants = array_merge(['finance:create'], $permissions);
        $dialog = view('finance/partials/studio_create_dialog', $data + [
            'financeRetry'=>['draft'=>$post + ['notes'=>'Income & notes'], 'errors'=>['amount_original'=>'Income error']],
        ]);
        check(substr_count($dialog, 'Income &amp; notes') === 1 && substr_count($dialog, 'Income error') === 1
            && str_contains($dialog, 'href="#amountOriginal"'), 'only the submitted dialog restores notes and errors');
        $page = view('finance/create', $data + ['patients' => [['id' => 73]], 'transaction_type_preset' => 'payment']);
        $drawers = view('patient/partials/context_quick_drawers', $data + [
            'patient' => ['id'=>73], 'patient_command_base_currency'=>'ILS',
        ]);
        check(preg_match('~<form id="patientPaymentDrawerForm".*?</form>~s', $drawers, $forms), 'payment drawer');
        $payment = $forms[0];
        check(preg_match('~<form id="patientChargeDrawerForm".*?</form>~s', $drawers, $charge)
            && substr_count($charge[0], 'name="request_key"') === 1
            && str_contains($charge[0], 'name="discount_mode"')
            && str_contains($charge[0], esc(lang('Finance.percentage'))), 'invoice drawer identity and discount choice');
        $canReceive = count($permissions) === 2;
        check(substr_count($payment, $context) === 1 && substr_count($payment, 'name="csrf"') === 1
            && substr_count($payment, 'name="request_key"') === 1 && str_contains($payment, 'name="creation_identity"')
            && str_contains($payment, 'name="return_to" data-patient-return value="patient/73"'), 'drawer identity');
        check(str_contains($payment, esc(lang('Finance.otherMoneyReceivedHelp'))), 'drawer explains standalone');
        check(str_contains($payment, esc(lang('ReceiptHandoff.denied'))) === !$canReceive, 'drawer colleague guidance');
        check(substr_count($drawers, 'data-receipt-handoff=') === (int) $canReceive, 'only payment offers handoff');
        check(preg_match('/<a data-patient-statement [^>]*\bhidden\b/', $payment) === (int) $canReceive,
            'drawer cannot navigate away while the invoice module is loading');
        check(str_contains($payment, 'type="button" data-invoice-retry hidden') === $canReceive, 'non-submitting retry');
        foreach (['data-invoice-continue','data-patient-statement','account=73','finance/receipt-draft','data-invoice-options'] as $field) {
            check(str_contains($payment, $field) === $canReceive, 'drawer grant for ' . $field);
        }
        check(substr_count($dialog, $context) === 2 && substr_count($page, $context) === 1,
            'transaction and expense templates and full page use current context');
        foreach ([$dialog, $page] as $html) {
            check(str_contains($html, 'data-payment-only') && !str_contains($html, 'data-payment-only hidden')
                && str_contains($html, esc(lang('Finance.otherMoneyReceivedHelp'))), 'standalone receipt explanation');
            check(!str_contains($html, '<option value="refund"'), 'fresh receipts cannot create standalone refunds');
            check(str_contains($html, 'data-show-patient-code'), 'duplicate patient identifier');
            check(str_contains($html, esc(lang('ReceiptHandoff.denied'))) === (count($permissions) < 2), 'permission handoff');
            check(substr_count($html, 'data-patient-statement') === (int) (count($permissions) === 2), 'settlement grants');
            check(!preg_match('/<a data-patient-statement [^>]*\bhidden\b/', $html), 'retain full form fallback');
        }
    }
    check(str_contains($dialog, 'data-open-on-load="true"') && str_contains($dialog, 'value="payment" selected')
        && str_contains($dialog, 'data-patient-statement href="/finance/statements?kind=patient&amp;task=receive&amp;account=73"'),
        'retry returns to the selected patient');
    $post['patient_id'] = '';
    check(str_contains(view('finance/partials/studio_create_dialog', $data + ['financeRetry'=>['draft'=>$post]]),
        'data-patient-statement href="/finance/statements?kind=patient&amp;task=receive"'), 'cleared patient');

    $post = [];
    $ledger = view('finance/index', $data);
    check(str_contains($ledger, 'href="#refund-source"') && str_contains($ledger, 'id="refund-source"')
        && str_contains($ledger, esc(lang('ReceiptLink.refundPaused'))), 'invoice recovery while corrections paused');
    $active = view('finance/index', $data + ['receipt_corrections_enabled' => true]);
    check(str_contains($active, esc(lang('ReceiptLink.linkRefund'))) && !str_contains($active, esc(lang('ReceiptLink.refundPaused'))),
        'active receipt refund handoff');
    check(str_contains($active, 'name="after_payment" value="distribute"')
        && str_contains($active, 'name="after_payment" value="credit"')
        && !str_contains($ledger, 'data-invoice-editor'), 'distribution respects the receipt switch');
    $quick = explode('</template>', explode('data-native-template="expense">', $ledger, 2)[1], 2)[0];
    check(!str_contains($quick, 'value="inventory_purchase"') && str_contains($ledger, 'data-native-create="full-page" href="/finance/expenses/create?category=laboratory'), 'specialized bills stay separate');
    if (($argv[1] ?? '') === '--render' && ($argv[2] ?? '') === $locale) {
        if (($argv[3] ?? '') === 'full') unset($data['clinic_today']);
        echo view('finance/partials/studio_create_dialog', $data);
        exit;
    }
    check(str_contains($quick, 'data-quick-expense') && str_contains($quick, 'value="2026-12-26"')
        && str_contains($quick, 'name="payment_status" value="paid"') && !str_contains($quick, 'name="counterparty_name"')
        && !str_contains($quick, 'name="amount_paid"') && substr_count($quick, ' required') === 4, 'short paid expense');
    $failed = ['source_modal'=>'studio_finance_expense','quick_expense'=>'1','currency'=>'ILS',
        'expense_category'=>'laboratory','payment_method'=>'cash','amount_original'=>'12.34','notes'=>'<test>'];
    $recovered = view('finance/partials/studio_create_dialog', $data + ['financeRetry'=>['draft'=>$failed,'error'=>'Fixture expense rejected']]);
    check(str_contains($recovered, 'value="12.34"') && str_contains($recovered, 'value="laboratory" selected')
        && str_contains($recovered, 'value="cash" selected') && str_contains($recovered, '&lt;test&gt;')
        && substr_count($recovered, 'Fixture expense rejected') === 1, 'quick expense recovery');
    $failed['currency']='USD';
    check(!str_contains(view('finance/partials/studio_create_dialog', $data + ['financeRetry'=>['draft'=>$failed,'error'=>'Changed']]), 'data-quick-expense'), 'no silent currency change');
    $salary = '/finance/expenses/create?category=salaries&amp;return_to=finance';
    check(str_contains($ledger, 'data-native-create="full-page" href="' . $salary . '"'), 'salary full page');
    check(substr_count($ledger, 'href="' . $salary . '"') === 2 && !str_contains($ledger, 'value="salaries"')
        && str_contains($ledger, 'value="laboratory"'), 'expense dialog salary handoff');
    check(str_contains($ledger, 'data-payment-only hidden') && !str_contains($ledger, 'name="checkout_request_key"'),
        'no payment preset or combined checkout');
    $post = ['source_modal' => 'studio_finance_expense', 'expense_category' => 'salaries', 'counterparty_name' => 'Staff A'];
    $restricted = $data;
    unset($restricted['expense_category_options']['salaries']);
    $cashier = view('finance/index', $restricted + ['financeRetry'=>['draft'=>$post]]);
    foreach (['category=salaries','Staff A','href="/finance/payables"','href="/finance/payouts"'] as $hidden) {
        check(!str_contains($cashier, $hidden), 'limited cashier '.$hidden);
    }
    check(str_contains($cashier, 'value="laboratory"'), 'ordinary expense remains available');
    $payouts = view('finance/payouts', ['canEditTeamFinance'=>false,'reviewScope'=>'read-only',
        'differences'=>[1=>[]],'outstandingReviews'=>[['attempt'=>'private-attempt']]] + $data);
    check(!str_contains($payouts, 'money-payout-form') && !str_contains($payouts, 'private-attempt')
        && !str_contains($payouts, '/difference') && str_contains($payouts, '"edit":false')
        && str_contains($payouts, '"reviewScope":"read-only"'), 'payout reader');
    $editor = view('components/studio_money_config', ['moneyMode'=>'payouts','canEditTeamFinance'=>true] + $data);
    check(str_contains($editor, '"edit":true'), 'payout editor');
    $fresh = view('finance/partials/studio_create_dialog', $data);
    check(!str_contains($fresh, 'Staff A') && str_contains($fresh, 'data-open-on-load="false"'), 'ignore ambient input');
    $retry = view('finance/partials/studio_create_dialog', $data + ['financeRetry'=>['draft'=>$post, 'error'=>'Check salary']]);
    check(substr_count($retry, 'Check salary') === 1, 'only one dialog error');
    check(str_contains($retry, 'data-reopen-mode="expense"') && str_contains($retry, 'value="salaries" selected')
        && str_contains($retry, 'value="Staff A"'), 'existing salary draft');
    $post = [];
    $query = ['category' => 'salaries'];
    $bill = view('finance/expense_create', $data + ['return_to' => 'finance', 'employee_request_key' => str_repeat('a', 32),
        'employee_options' => [['employee_id' => 8, 'display_name' => 'Staff <A>', 'reference_code' => 'S8']]]);
    check(str_contains($bill, 'name="employee_request_key" value="' . str_repeat('a', 32) . '"')
        && str_contains($bill, 'name="employee_id"') && str_contains($bill, 'Staff &lt;A&gt; · S8')
        && str_contains($bill, 'value="salaries" selected') && str_contains($bill, 'name="return_to" value="finance"'),
        'full salary form has the employee choices, server key and return');

    $query = [];
    $record = ['transaction_id' => 'S1', 'amount' => 20, 'tax_amount' => 0,
        'payment_status' => 'partial', 'payment_method' => 'card', 'description' => '', 'service_details' => '', 'notes' => ''];
    foreach (['invoice' => 'invoicePaymentMethod', 'payment' => 'paymentMethodLabel'] as $kind => $method) {
        $print = view('finance/invoice', $data + ['finance' => ['transaction_type' => $kind, 'discount_amount' => $kind === 'invoice' ? 2 : 0] + $record,
            'patient' => null, 'examination' => null, 'clinic' => ['name' => 'Demo'], 'booked_unit' => 'ILS',
            'payments' => $kind === 'invoice' ? [['type' => 'payment', 'amount' => 5, 'booked_unit' => 'ILS',
                'payment_method' => 'cash', 'notes' => '']] : []]);
        check(str_contains($print, '<dt>' . esc(lang("Finance.$method")) . '</dt><dd><bdi>' . esc(lang('Finance.card')) . '</bdi>'),
            "$kind original method");
        if ($kind === 'invoice') {
            foreach ($locale === 'ar' ? ['قيمة الخدمة', 'الخصم'] : ['Service amount', 'Discount'] as $caption) {
                check(str_contains($print, '<dt>' . $caption . '</dt>'), "invoice $caption");
            }
            check(str_contains($print, '<dt>' . esc(lang('Finance.method')) . '</dt><dd><bdi>' . esc(lang('Finance.cash')) . '</bdi>')
                && str_contains($print, '+5.00 ILS'), 'receipt retains its own method and amount');
        }
    }
    $invoice = ['transaction_type'=>'invoice', 'amount'=>100, 'discount_amount'=>0, 'amount_paid'=>60] + $record;
    $copy = $data + ['patient'=>null, 'examination'=>null, 'clinic'=>['name'=>'Demo'],
        'currentInvoice'=>['status'=>'unknown', 'due'=>null, 'eligible'=>false]];
    $field = static fn($key, $value) => '<dt>' . esc(lang('Finance.' . $key)) . '</dt><dd><bdi>' . esc($value) . '</bdi>';
    $receipt = ['type'=>'payment', 'amount'=>60, 'payment_method'=>'cash', 'booked_unit'=>'USD'];
    $mixed = view('finance/invoice', $copy + ['finance'=>$invoice, 'booked_unit'=>'ILS',
        'payments'=>[$receipt], 'net_cash'=>60, 'paid_total'=>60]);
    check(str_contains($mixed, $field('totalSettled', lang('Finance.unknown')))
        && str_contains($mixed, $field('netCashReceived', lang('Finance.unknown')))
        && str_contains($mixed, $field('amount', '+60.00 USD')) && !str_contains($mixed, '60.00 ILS'),
        'a receipt in another booked unit cannot confirm cached settlement');
    $paid = ['payment_status'=>'paid', 'amount_paid'=>100] + $invoice;
    $summary = App\Services\FinanceDocumentSummary::settlement($paid, [], 'ILS');
    check($summary['totalSettled'] === '100.00 ILS' && $summary['netCashReceived'] === lang('Finance.unknown'),
        'a paid legacy invoice retains recorded settlement without claiming cash');
    $matched = ['booked_unit'=>'ILS'] + $receipt;
    $summary = App\Services\FinanceDocumentSummary::settlement($paid, [$matched], 'ILS');
    check($summary['totalSettled'] === '60.00 ILS', 'verified receipts take precedence over the document cache');
    $unverified = ['booked_unit'=>null, 'amount'=>40] + $receipt;
    $summary = App\Services\FinanceDocumentSummary::settlement($paid, [$matched, $unverified], 'ILS');
    check($summary['totalSettled'] === lang('Finance.unknown'), 'one missing receipt unit prevents a combined total');

    $legacy = ['currency'=>'ILS', 'amount_original'=>'0.00', 'exchange_rate'=>'1.000000'] + $invoice;
    $print = view('finance/invoice', $copy + ['finance'=>$legacy]);
    check(str_contains($print, $field('totalAmountUpper', '100.00 ' . lang('Finance.providerCurrencyUnknown')))
        && !str_contains($print, '<dt>' . esc(lang('Finance.originalAmount')) . '</dt>')
        && !str_contains($print, '<dt>' . esc(lang('Finance.exchangeRate')) . '</dt>'),
        'migration defaults do not establish an original amount or exchange rate');
    $converted = ['amount_original'=>'25.00', 'currency'=>'USD', 'exchange_rate'=>'4.000000'] + $invoice;
    $print = view('finance/invoice', $copy + ['finance'=>$converted, 'booked_unit'=>'ILS']);
    check(str_contains($print, $field('originalAmount', '25.00 USD')) && str_contains($print, $field('exchangeRate', '4.00')),
        'original conversion evidence remains printable');
    $print = view('finance/invoice', $copy + ['finance'=>['exchange_rate'=>0] + $converted, 'booked_unit'=>'ILS']);
    check(str_contains($print, $field('exchangeRate', lang('Finance.unknown'))), 'unusable historical rate');

    $transferData = $data + ['reporting_currency' => 'ILS'];
    $transfers = view('finance/transfers', $transferData);
    $transferRetry = view('finance/transfers', $transferData + ['financeRetry'=>[
        'draft'=>['notes'=>'Bank & desk', 'amount'=>'13.456', 'expected_currency'=>'ILS'],
        'errors'=>['amount'=>'Finance.creationFields.amount'],
    ]]);
    check(str_contains($transferRetry, 'Bank &amp; desk') && str_contains($transferRetry, 'value="13.456"')
        && str_contains($transferRetry, 'name="expected_currency" value="ILS"')
        && str_contains($transferRetry, '<bdi dir="ltr">ILS</bdi>')
        && str_contains($transferRetry, 'href="#transfer-amount"') && !str_contains($transferRetry, 'Finance.creationFields.')
        && str_contains($transferRetry, esc(lang('Finance.creationFields.amount'))), 'localized transfer recovery');
    $mismatchRetry = view('finance/transfers', $data + ['reporting_currency' => 'USD', 'financeRetry'=>[
        'draft'=>['notes'=>'Bank & desk', 'amount'=>'13.45', 'expected_currency'=>'ILS'],
        'errors'=>['amount'=>'FinanceTransfer.currencyChanged'],
    ]]);
    check(str_contains($mismatchRetry, 'Bank &amp; desk') && !str_contains($mismatchRetry, 'value="13.45"')
        && str_contains($mismatchRetry, 'name="expected_currency" value="USD"')
        && str_contains($mismatchRetry, '<bdi dir="ltr">USD</bdi>')
        && str_contains($mismatchRetry, esc(lang('FinanceTransfer.currencyChanged')))
        && !str_contains($mismatchRetry, 'FinanceTransfer.'), 'transfer currency mismatch recovery');
    $missingCurrency = view('finance/transfers', $data);
    check(str_contains($missingCurrency, esc(lang('FinanceTransfer.createCurrencyUnavailable')))
        && str_contains($missingCurrency, 'class="button primary" disabled>')
        && !str_contains($missingCurrency, '<bdi dir="ltr"></bdi>'), 'missing transfer currency fails closed');
    $unavailableRetry = view('finance/transfers', $data + ['reporting_currency' => 'ZZZ', 'financeRetry'=>[
        'draft'=>['notes'=>'Bank & desk', 'amount'=>'13.45', 'expected_currency'=>'ILS'],
        'errors'=>['amount'=>'FinanceTransfer.createCurrencyUnavailable'],
    ]]);
    check(str_contains($unavailableRetry, 'Bank &amp; desk') && !str_contains($unavailableRetry, 'value="13.45"')
        && str_contains($unavailableRetry, esc(lang('FinanceTransfer.createCurrencyUnavailable')))
        && !str_contains($unavailableRetry, esc(lang('FinanceTransfer.currencyChanged')))
        && str_contains($unavailableRetry, 'class="button primary" disabled>')
        && !str_contains($unavailableRetry, 'FinanceTransfer.'), 'unavailable transfer currency recovery');
    $flash = ['success' => 'Employee saved <ok>', 'error' => 'Employee error <bad>'];
    $employees = view('finance/employees', ['title'=>'Staff', 'employees'=>[
        ['employee_id'=>5, 'display_name'=>'Demo', 'reference_code'=>'S5', 'is_active'=>true],
    ]]);
    $flash = [];
    // layouts/studio.php owns session('success'); employees.php must not duplicate it while keeping session('error').
    check(!str_contains($employees, 'Employee saved &lt;ok&gt;')
        && str_contains($employees, 'class="money-warning" role="alert">Employee error &lt;bad&gt;</p>'),
        'employees view avoids duplicate success banner and keeps error alert');
    check(substr_count($transfers, $context) === 1 && substr_count($employees, $context) === 1,
        'transfer and new employee carry context once');
    $grants = ['inventory:view', 'inventory:edit'];
    check(substr_count(view('providers/index', $data), $context) === 1, 'supplier dialog context');
    check(substr_count($transfers, '<h2>' . esc(lang('Finance.recentTransfers')) . '</h2>') === 1
        && str_contains($transfers, '<h2>' . esc(lang('Finance.ownerSummaryTitle')) . '</h2>'), 'transfer headings');
    foreach ([
        [['inventory:view','finance:view'], 'Studio.partnerDirectory', true, true],
        [['inventory:view'], 'Provider.filterSuppliers', true, false],
        [['finance:view'], 'Provider.filterProviders', false, true],
    ] as [$grants, $heading, $inventory, $finance]) {
        $partners = view('providers/index', ['teamFinance'=>$finance] + $data);
        preg_match_all('~<h2\b[^>]*>(.*?)</h2>~s', $partners, $directoryHeadings);
        check(str_contains($partners, '<h1>' . esc(lang($heading)) . '</h1>')
            && str_contains($partners, '<h2 id="money-list-title">' . esc(lang('Provider.directoryList')) . '</h2>')
            && str_contains($partners, 'aria-labelledby="money-list-title"')
            && !in_array(esc(lang($heading)), $directoryHeadings[1], true), 'directory headings');
        check(str_contains($partners, 'data-money-stat="active_suppliers"') === $inventory
            && str_contains($partners, 'data-money-stat="total_providers"') === $finance
            && str_contains($partners, 'data-money-type=') === ($inventory && $finance), 'directory filter and totals');
    }
}
echo "Finance task entry, salary handoff, invoice print and headings passed in EN and AR.\n";
