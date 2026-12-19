<?php
// Render the real finance record with synthetic rows, without CI bootstrap or storage.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3) . '/app/');
$locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
$expense = ($argv[2] ?? '') === 'expense';
$canEdit = ($argv[2] ?? '') !== 'viewer';
foreach (['Finance', 'Studio', 'UI'] as $group) {
    $labels[$group] = require APPPATH . "Language/$locale/$group.php";
}
foreach (['FinanceDocumentSummary', 'FinanceTreasuryService', 'ProviderCurrencySummary', 'FinanceWebMoney'] as $class) {
    require APPPATH . "Services/$class.php";
}
function helper($name) {}
function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function lang($key) {
    [$group, $name] = explode('.', $key, 2);
    return $GLOBALS['labels'][$group][$name] ?? $key;
}
function view($name, $data = []) { return ''; }
function config($name) { return (object) ['enabled' => false]; }
function asset_version($path) { return 'fixture'; }
function csrf_field() { return '<input type="hidden" name="csrf" value="synthetic">'; }
function formatDate($date) { return $date; }
function workflow_back($path) { return base_url($path); }
function workflow_context_url($path) { return base_url($path); }
function base_url($path) { return '/' . $path; }
function has_permission($module, $action) { return $action === 'view' || $GLOBALS['canEdit']; }
function settings() {
    return new class {
        public function get($key, $default = null) { return $default; }
    };
}
function service($name) {
    return new class {
        public function getLocale() { return $GLOBALS['locale']; }
        public function getGet($key) { return null; }
    };
}

class ReceiptView
{
    public function extend($layout) {}
    public function section($name) {}
    public function endSection() {}

    public function render(bool $expense): void
    {
        $patient = $examination = null;
        $base_currency = $booked_unit = 'ILS';
        $currency_options = ['ILS', 'USD', 'EUR'];
        $supports_payment_exchange_fields = $expense_payable = true;
        $refundable_cash = $net_cash = 15;
        $paid_total = 20;
        $provider_payouts = $expense ? [] : [[
            'id' => 9, 'finance_id' => 17, 'currency' => 'ILS', 'gross_amount' => 100,
            'provider_share_amount' => 10, 'provider_paid_amount' => 0, 'provider_balance_due' => 10,
        ]];
        $provider_payout_summary = \App\Services\ProviderCurrencySummary::summarize($provider_payouts);
        $finance = [
            'id' => 17, 'transaction_id' => 'SYN-17', 'transaction_date' => '2026-02-14',
            'transaction_type' => $expense ? 'expense' : 'invoice', 'currency' => 'ILS',
            'amount' => 100, 'discount_amount' => 0, 'tax_amount' => 0, 'amount_paid' => 20,
            'payment_method' => 'cash', 'payment_status' => 'partial',
        ];
        foreach (\App\Services\FinanceTreasuryService::ACCOUNTS as $account) {
            $liquidity_account_options[$account] = lang('Finance.liquidityAccount.' . $account);
        }
        // The first row deliberately differs from today's card default. Never infer historical custody.
        $payments = [
            ['id' => 31, 'type' => 'payment', 'payment_method' => 'card', 'liquidity_account' => 'safe_cash', 'amount' => 10],
            ['id' => 32, 'type' => 'payment', 'payment_method' => 'check', 'liquidity_account' => null, 'amount' => 5],
            ['id' => 33, 'type' => 'adjustment', 'payment_method' => 'cash', 'liquidity_account' => null, 'amount' => 5],
        ];
        foreach ($payments as $index => $payment) {
            $payments[$index] += ['booked_unit' => 'ILS', 'payment_date' => '2026-02-15'];
        }
        include APPPATH . 'Views/finance/show.php';
    }
}
(new ReceiptView())->render($expense);
