<?php

declare(strict_types=1);

use App\Services\SupplierBillReview;

define('APPPATH', dirname(__DIR__, 2) . '/app/');
require APPPATH . 'Services/SupplierBillReview.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$first = [
    'clinic_id' => 9, 'supplier_id' => 7, 'id' => 1, 'transaction_id' => 'B-1',
    'transaction_date' => '2026-12-20', 'currency' => 'ILS', 'gross' => '20.00',
    'settled_total' => 0, 'open_balance' => 20, 'payment_status' => 'pending',
    'description' => '<sample>', 'unavailable' => false,
];
$second = ['id' => 2, 'transaction_id' => 'B-2', 'gross' => '20.0', 'payment_status' => 'partial',
    'settled_total' => 5, 'open_balance' => 15] + $first;
$receipt = ['source_entity_type' => 'inventory_receive', 'source_entity_id' => 42];
$pair = [$first, $second];
check(array_column(SupplierBillReview::groups($pair), 'reason') === ['sameTotal'], 'duplicate date and total');
foreach (['clinic_id' => 10, 'supplier_id' => 8, 'currency' => 'USD', 'transaction_date' => null,
    'gross' => '20.01', 'unavailable' => true, 'payment_status' => 'cancelled', 'id' => 1] as $key => $value) {
    check(!SupplierBillReview::groups([$first, [$key => $value] + $second]), "false match on $key");
}
foreach ([$second, ['gross' => null, 'unavailable' => true] + $second] as $other) {
    $groups = SupplierBillReview::groups([$receipt + $first, $receipt + $other]);
    check(array_column($groups, 'reason') === ['sameReceipt'], 'one receipt warning');
}
check(!SupplierBillReview::groups([$receipt + $first, ['clinic_id' => 10] + $receipt + $second]), 'receipt scope');

// Render the actual statement without booting the application or opening a database.
function has_permission($module, $action) { return in_array($action, $GLOBALS['allowed'], true); }
function helper($name) {}
function session($key) { return null; }
function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function asset_version($path) { return 'test'; }
function base_url($path) { return $path; }
function site_url($path) { return $path; }
function workflow_context_url($path, $return) { return $path . '|return=' . $return; }
function lang($key, $params = []) {
    [$file, $name] = explode('.', $key, 2);
    return $GLOBALS['translations'][$file][$name] ?? $key;
}

class StatementRenderer
{
    public function extend($layout) {}
    public function section($section) {}
    public function endSection() {}
    public function render(array $expenses, bool $active = true): string
    {
        $supplier = ['id' => 7, 'name' => 'Test', 'is_active' => $active];
        $currency_symbol = '₪';
        ob_start();
        include APPPATH . 'Views/inventory/supplier_show.php';
        return ob_get_clean();
    }
}

$renderer = new StatementRenderer();
foreach (['en', 'ar'] as $locale) {
    foreach (['Finance', 'Studio', 'Inventory', 'SupplierBills'] as $file) {
        $translations[$file] = require APPPATH . "Language/$locale/$file.php";
    }
    $allowed = ['view', 'create'];
    $html = $renderer->render([$receipt + $first, $receipt + $second]);
    foreach (['finance/1|return=inventory/suppliers/7', 'finance/2|return=inventory/suppliers/7',
        'finance/expenses/create?supplier_id=7|return=inventory/suppliers/7', '#42', '&lt;sample&gt;',
        lang('SupplierBills.sameReceipt'), lang('SupplierBills.partial'), lang('Finance.unpaid')] as $expected) {
        check(str_contains($html, $expected), "$locale missing $expected");
    }
    check(!str_contains($html, 'SupplierBills.') && !str_contains($html, '<sample>'), 'translations and escaping');
    $paid = ['id' => 3, 'transaction_id' => 'B-3', 'payment_status' => 'paid', 'settled_total' => 20, 'open_balance' => 0] + $first;
    $retry = $renderer->render([$first, $second, $paid]);
    check(str_contains($retry, lang('SupplierBills.sameTotal')) && str_contains($retry, lang('Finance.paid'))
        && str_contains($retry, 'finance/3|return=inventory/suppliers/7'), 'recover a paid bill after an interrupted save');
    check(!str_contains($renderer->render([$first]), '<details>'), 'single bill warning');
    check(!str_contains($renderer->render([], false), 'expenses/create'), 'inactive supplier');
    $allowed = ['view'];
    check(!str_contains($renderer->render($pair), 'expenses/create'), 'read only');
    $allowed = ['create'];
    $hidden = $renderer->render($pair);
    check(!str_contains($hidden, 'B-1') && !str_contains($hidden, 'expenses/create'), 'finance hidden');
}
echo "Supplier bill review passed (EN/AR)\n";
