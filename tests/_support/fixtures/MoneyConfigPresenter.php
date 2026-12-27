<?php
// Real presenter with a mocked permission helper, no framework/database bootstrap.
if (PHP_SAPI !== 'cli') { exit(2); }
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$translations = [];
foreach (['Finance', 'Studio', 'Provider'] as $group) {
    $translations[$group] = require dirname(__DIR__, 3) . '/app/Language/' . $locale . '/' . $group . '.php';
}
function lang($key, $args = []) { [$group, $name] = explode('.', $key, 2); return $GLOBALS['translations'][$group][$name] ?? $key; }
function base_url($path) { return 'http://synthetic.invalid/' . $path; }
function has_permission($module, $action) {
    global $scenario, $exportChecks, $moneyMode;
    if ($module !== 'finance') return false;
    if (!$scenario) return $moneyMode === 'payables' && $action === 'view';
    if ($action === 'export') {
        $exportChecks++;
        return $scenario !== 'no-role';
    }
    return $action === 'view' && $scenario !== 'no-view';
}
if (!function_exists('formatCurrency')) { function formatCurrency($amount) { return number_format((float) $amount, 2) . ' ILS'; } }
// Caller-supplied data must never override the actual permission helper.
$permissions = ['view'=>true, 'edit'=>true, 'delete'=>true, 'export'=>true, 'supplier'=>true];
$moneyMode = $argv[2] ?? 'payouts';
if ($moneyMode === 'payables') {
    $rows = [['id' => 1, 'expense_category' => 'salaries', 'total_amount' => 1000.0, 'balance_due' => 1000.0]];
}
echo '<!DOCTYPE html><meta charset="utf-8">';
$scenario = $argv[3] ?? null;
if ($scenario) {
    define('APPPATH', dirname(__DIR__, 3) . '/app/');
    $exportChecks = 0;
    function session($key = null) { return null; }
    function helper($name) {}
    function asset_version($path) { return 'fixture'; }
    function formatDate($date) { return $date; }
    function esc($value, $context = null) { return htmlspecialchars((string) $value, ENT_QUOTES); }
    function view($path, $data = []) { return ''; }
    $data = ['teamEarnings' => $scenario !== 'cashier', 'permissions' => $permissions, 'can_access_finance_reports' => false];
    if ($scenario !== 'missing-plan') {
        $data['can_export_finance'] = match ($scenario) {
            'invalid-plan' => 'true', 'no-plan' => false, default => true,
        };
    }
    if ($moneyMode === 'payables') {
        $rows[0]['supplier_email'] = 'hidden contact';
        $data['rows'] = $rows;
    }
    (new class {
        public function extend($layout) {}
        public function section($name) {}
        public function endSection() {}
        public function getData() { return $this->data; }
        private array $data;
        public function render(string $page, array $data) {
            $this->data = $data;
            extract($data);
            require APPPATH . "Views/finance/{$page}.php";
        }
    })->render($moneyMode === 'ledger' ? 'index' : 'payables', $data);
    if ($exportChecks > 1) throw new LogicException('Duplicate export check');
    exit;
}
require dirname(__DIR__, 3) . '/app/Views/components/studio_money_config.php';
