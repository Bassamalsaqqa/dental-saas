<?php
// php -n tests/standalone/FinanceTaskEntry.php — synthetic views only, no CI bootstrap or storage.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require APPPATH . 'Helpers/navigation_helper.php';
foreach (['NavigationService', 'FinanceWebMoney', 'InvoicePickerState', 'ClinicalChargeLineService',
    'ProviderAllocationInput', 'FinanceDocumentSummary', 'ProviderCurrencySummary'] as $class) {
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
function formatDate($date) { return $date; }
function formatCurrency($amount) { return number_format($amount, 2) . ' ILS'; }
function esc($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function lang($key, $args = []) {
    static $labels = [];
    $locale = $GLOBALS['locale'];
    [$group, $name] = explode('.', $key, 2);
    $labels[$locale][$group] ??= require APPPATH . "Language/$locale/$group.php";
    $text = $labels[$locale][$group][$name] ?? $key;
    foreach ($args as $field => $value) $text = str_replace('{' . $field . '}', (string) $value, $text);
    return $text;
}
function config() { return (object) ['enabled' => false]; }
function has_permission($module, $action) { return in_array("$module:$action", $GLOBALS['grants'], true); }
function old($key, $default = '') { return $GLOBALS['post'][$key] ?? $default; }
function session($key = null) {
    if ($key === '_ci_old_input') return ['post' => $GLOBALS['post']];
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
    $data = ['base_currency' => 'ILS', 'locale' => $locale, 'is_rtl' => $locale === 'ar',
        'expense_category_options' => ['salaries' => 'Salary', 'laboratory' => 'Lab']];
    $grants = ['finance:view'];
    $viewer = view('finance/index', $data);
    check(!str_contains($viewer, 'finance-create-dialog') && !str_contains($viewer, 'category=salaries'), 'view only');

    $post = ['source_modal' => 'studio_finance_transaction', 'transaction_type' => 'payment', 'patient_id' => '73'];
    foreach ([['finance:view'], ['finance:edit'], ['finance:view', 'finance:edit']] as $permissions) {
        $grants = array_merge(['finance:create'], $permissions);
        $dialog = view('finance/partials/studio_create_dialog', $data);
        $page = view('finance/create', $data + ['patients' => [['id' => 73]], 'transaction_type_preset' => 'payment']);
        foreach ([$dialog, $page] as $html) {
            check(str_contains($html, 'data-payment-only') && !str_contains($html, 'data-payment-only hidden')
                && str_contains($html, esc(lang('Finance.otherMoneyReceivedHelp'))), 'standalone receipt explanation');
            check(substr_count($html, 'data-patient-statement') === (int) (count($permissions) === 2), 'settlement grants');
        }
    }
    check(str_contains($dialog, 'data-open-on-load="true"') && str_contains($dialog, 'value="payment" selected')
        && str_contains($dialog, 'data-patient-statement href="/finance/statements?kind=patient&amp;account=73"'),
        'retry returns to the selected patient');
    $post['patient_id'] = '';
    check(str_contains(view('finance/partials/studio_create_dialog', $data),
        'data-patient-statement href="/finance/statements?kind=patient"'), 'cleared patient');

    $post = [];
    $ledger = view('finance/index', $data);
    $salary = '/finance/expenses/create?category=salaries&amp;return_to=finance';
    check(str_contains($ledger, 'data-native-create="full-page" href="' . $salary . '"'), 'salary full page');
    check(substr_count($ledger, 'href="' . $salary . '"') === 2 && !str_contains($ledger, 'value="salaries"')
        && str_contains($ledger, 'value="laboratory"'), 'expense dialog salary handoff');
    check(str_contains($ledger, 'data-payment-only hidden') && !str_contains($ledger, 'name="checkout_request_key"'),
        'no payment preset or combined checkout');
    $post = ['source_modal' => 'studio_finance_expense', 'expense_category' => 'salaries', 'counterparty_name' => 'Staff A'];
    $retry = view('finance/partials/studio_create_dialog', $data);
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
    $transfers = view('finance/transfers', $data);
    check(substr_count($transfers, '<h2>' . esc(lang('Finance.recentTransfers')) . '</h2>') === 1
        && str_contains($transfers, '<h2>' . esc(lang('Finance.ownerSummaryTitle')) . '</h2>'), 'transfer headings');
    $partners = view('providers/index', $data);
    check(str_contains($partners, '<h1>' . esc(lang('Studio.partnerDirectory')) . '</h1>')
        && str_contains($partners, '<h2>' . esc(lang('TenantMisc.rowsBehindReport')) . '</h2>')
        && !str_contains($partners, '<h2>' . esc(lang('Studio.partnerDirectory')) . '</h2>'), 'directory headings');
}
echo "Finance task entry, salary handoff, invoice print and headings passed in EN and AR.\n";
