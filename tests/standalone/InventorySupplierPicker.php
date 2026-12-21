<?php
// Synthetic Studio forms only. No application boot, database, session or network.
// --render en|ar create|edit|dialog [retry|retired|creator] supplies the offline browser check.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require_once APPPATH.'Libraries/StudioContext.php';
function helper($name) {}
function asset_version($path) { return 'fixture'; }
function base_url($path) { return '/' . $path; }
function workflow_cancel($path, $return) { return base_url($return); }
function csrf_field() { return '<input type="hidden" name="csrf" value="fixture">'; }
function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function lang($key) {
    static $labels = [];
    [$group, $label] = explode('.', $key, 2);
    $locale = $GLOBALS['locale'];
    $labels[$locale][$group] ??= require APPPATH . "Language/$locale/$group.php";
    return $labels[$locale][$group][$label] ?? throw new LogicException("Missing $key in $locale");
}
function old($key, $default = '', $escape = 'html') {
    if (!isset($GLOBALS['draft'][$key])) return $default;
    return $escape ? esc($GLOBALS['draft'][$key]) : $GLOBALS['draft'][$key];
}
function session($key) { return $key === 'errors' ? $GLOBALS['errors'] : null; }
function has_permission($module, $action) {
    return $module === 'inventory' && in_array($action, $GLOBALS['grants'], true);
}
function settings() {
    return new class {
        public function get($key, $default) { return $default; }
        public function getCurrencySymbol() { return '₪'; }
    };
}
function service($name) { return new class { public function getLocale() { return $GLOBALS['locale']; } }; }
function view($path, $data = []) {
    extract($data, EXTR_SKIP);
    ob_start();
    include APPPATH . "Views/$path.php";
    return ob_get_clean();
}

// Use the real item pages, inventory index and native dialogs inside a minimal Studio shell.
final class InventoryPresenter {
    private array $sections = [];
    private string $section;
    public function __construct(private array $data) {}
    public function getData() { return $this->data; }
    public function extend($layout) {}
    public function section($name) { $this->section = $name; ob_start(); }
    public function endSection() { $this->sections[$this->section] = ob_get_clean(); }
    public function render($surface) {
        extract($this->data);
        ob_start();
        include APPPATH . 'Views/inventory/' . ($surface === 'dialog' ? 'index' : $surface) . '.php';
        ob_end_clean();
        $locale = $GLOBALS['locale'];
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';
        $scripts = $surface === 'dialog' ? '' : $this->sections['scripts']; // No stock table requests.
        return <<<HTML
        <!doctype html><html lang="$locale" dir="$dir"><head><meta charset="utf-8">
        <meta name="csrf-name" content="csrf"><meta name="csrf-token" content="fixture">
        <link rel="stylesheet" href="/assets/css/studio.css"><link rel="stylesheet" href="/assets/css/studio-theme.css">
        <link rel="stylesheet" href="/assets/css/studio-workspace.css"><link rel="stylesheet" href="/assets/css/studio-scale.css">
        {$this->sections['styles']}<link rel="stylesheet" href="/assets/css/studio-controls.css"></head>
        <body class="studio"><div id="application"><nav id="studio-nav"></nav>
        <main id="studio-workspace">{$this->sections['content']}</main></div>
        <script defer src="/assets/js/studio.js"></script>$scripts
        <script defer src="/assets/js/studio-controls.js"></script></body></html>
        HTML;
    }
}

function renderItem($surface, $scenario = '') {
    $GLOBALS['grants'] = match ($scenario) {
        'viewer' => ['view'], 'creator' => ['view', 'create'], default => ['view', 'create', 'edit'],
    };
    $GLOBALS['errors'] = $scenario === 'retry' ? ['supplier_id' => 'Review selection'] : [];
    $GLOBALS['draft'] = ['purchase_date' => '2026-12-19'] + match ($scenario) {
        'retry' => ['supplier_id' => '22', 'supplier' => 'A & B "local"', 'source_modal' => 'inventory_quick_create',
            'rendered_context' => 'obsolete'],
        'clear' => ['supplier_id' => '', 'supplier' => 'Manual'],
        'unknown' => ['supplier_id' => '899', 'supplier' => 'Manual'],
        default => [],
    };
    $retired = in_array($scenario, ['retired', 'unnamed'], true);
    return (new InventoryPresenter([
        'record_revision' => str_repeat('d', 64),
        'supplier_directory' => [['id' => 11, 'name' => 'Alpha & <Co>'], ['id' => 22, 'name' => 'مُوَرِّد الأسنان']],
        'item' => $surface !== 'edit' ? [] : ['id' => 41, 'supplier_id' => $retired ? 88 : 11, 'supplier' => $scenario === 'unnamed' ? '' : 'Earlier & <Co>',
            'quantity' => 5, 'category' => 'equipment', 'unit' => 'boxes', 'status' => 'inactive'],
        'categories' => ['equipment' => 'Equipment'], 'currencies' => ['ILS', 'USD'],
        'preferred_supplier_link' => $surface === 'edit' ? [
            'id' => 97,
            'matched_supplier_id' => $scenario === 'split' ? 22 : 11,
            'supplier_name' => $scenario === 'split' ? 'مُوَرِّد الأسنان' : 'Alpha & <Co>',
            'currency' => 'USD',
        ] : null, 'return_to' => 'inventory',
    ]))->render($surface);
}

function itemPage($surface, $scenario = '') {
    $dom = new DOMDocument();
    $dom->loadHTML(renderItem($surface, $scenario), LIBXML_NOERROR | LIBXML_NONET);
    return new DOMXPath($dom);
}
function checkItem($ok, $message) {
    if (!$ok) throw new RuntimeException($GLOBALS['locale'] . ' ' . $message);
}

if (($argv[1] ?? '') === '--render') {
    $locale = ($argv[2] ?? '') === 'ar' ? 'ar' : 'en';
    if (!in_array($argv[3] ?? '', ['create', 'edit', 'dialog'], true)) exit(2);
    echo renderItem($argv[3], $argv[4] ?? '');
    exit;
}

$select = '//select[@name="supplier_id"]';
foreach (['en', 'ar'] as $locale) {
    foreach (['create', 'edit', 'dialog'] as $surface) {
        $page = itemPage($surface);
        checkItem($page->evaluate('string(//input[@name="record_revision"]/@value)') === ($surface === 'edit' ? str_repeat('d', 64) : ''),
            "$surface correct item revision");
        checkItem($page->evaluate("count($select)") === 1.0 && $page->evaluate("boolean($select" .
            '[@id="supplier_id" and @data-studio-local-picker and not(@required or @disabled or @hidden) and option[1][@value=""]])'),
            "$surface native supplier");
        checkItem($page->evaluate('count(//select[@data-studio-local-picker])') === 1.0
            && $page->evaluate('boolean(//label[@for="supplier_id"] and //select[@name="category" and @required])')
            && $page->evaluate("string($select/@data-placeholder)") === lang('Inventory.noLinkedSupplier')
            && $page->evaluate("string($select/@data-search-empty)") === lang('Studio.searchEmpty')
            && $page->evaluate("string($select/@data-clear-label)") === lang('Studio.clear'), "$surface labels");
        checkItem($page->evaluate('count(//script[@defer and contains(@src,"studio-patient-picker.js")])') === 1.0
            && $page->evaluate('count(//script[@defer and contains(@src,"studio-items.js")])') === 1.0
            && !$page->evaluate('boolean(//script[starts-with(@src,"http")] | //link[starts-with(@href,"http")])'), "$surface local assets");
        $action = $surface === 'edit' ? '/inventory/41/update' : '/inventory/store';
        checkItem($page->evaluate("boolean($select/ancestor::form[@action='$action' and @method='post' and input[@name='csrf']])")
            && $page->evaluate("string($select/option[@value='11'])") === 'Alpha & <Co>'
            && $page->evaluate("string($select/option[@selected]/@value)") === ($surface === 'edit' ? '11' : ''), "$surface POST");
        checkItem($page->evaluate('boolean(//button[@data-dialog="item-supplier-dialog" and @hidden] and //form[@id="item-supplier-form"])'),
            "$surface progressive quick add");
        $supplierForm = '//form[@id="item-supplier-form"]';
        checkItem($page->evaluate("string($supplierForm/@data-context-changed)") === lang('Inventory.supplierContextChanged')
            && $page->evaluate("string($supplierForm/@data-uncertain)") === lang('Inventory.supplierUnconfirmed')
            && lang('Inventory.supplierContextChanged') !== lang('Inventory.supplierUnconfirmed')
            && $page->evaluate('boolean(//*[@id="item-supplier-feedback" and @role="alert" and @tabindex="-1"])'),
            "$surface supplier outcomes and focus");
        $retry = itemPage($surface, 'retry');
        checkItem($retry->evaluate($surface === 'dialog'
            ? 'boolean(//dialog[@data-open-on-load="true"]//section[@data-native-errors and @tabindex="-1"])'
            : 'boolean(//section[@role="alert" and @autofocus and @tabindex="-1"])'), "$surface retry focus");
        foreach ([$action, '/inventory/suppliers/quick-create'] as $target) {
            $field = "//form[@action='$target']/input[@type='hidden' and @name='rendered_context']";
            checkItem($retry->evaluate("count($field)") === 1.0
                && $retry->evaluate("string($field/@value)") === App\Libraries\StudioContext::marker(),
                "$surface $target fresh context on retry");
        }
        checkItem($retry->evaluate("string($select/option[@selected]/@value)") === '22'
            && $retry->evaluate('string(//input[@id="supplier"]/@value)') === 'A & B "local"'
            && $retry->evaluate('boolean(//a[@href="#supplier_id"])'), "$surface rejected draft");
        foreach (['clear', 'unknown'] as $scenario) {
            $manual = itemPage($surface, $scenario);
            checkItem(!$manual->evaluate("boolean($select/option[@selected or @value='899'])")
                && $manual->evaluate('string(//input[@id="supplier"]/@value)') === 'Manual', "$surface $scenario");
        }
        if ($surface !== 'edit') {
            $restricted = itemPage($surface, 'creator');
            checkItem($restricted->evaluate("boolean($select)") && !$restricted->evaluate(
                'boolean(//button[@data-dialog="item-supplier-dialog"] | //dialog[@id="item-supplier-dialog"])'), "$surface create only");
        }
    }
    checkItem(!itemPage('dialog', 'viewer')->evaluate("boolean($select | //script[contains(@src,'studio-patient-picker.js')])"), 'viewer');
    $active = itemPage('edit');
    checkItem($active->evaluate('boolean(//input[@name="purchasing_link_id" and @value="97"]
        and //select[@name="supplier_price_currency"]/option[@selected and @value="USD"])'), 'bound terms');
    checkItem(itemPage('edit', 'split')->evaluate('boolean(//a[@href="/inventory/41#suppliers"] and not(//input[@name="supplier_sku"]))'),
        'independent reorder terms stay on the correct supplier');
    foreach (['retired' => 'Earlier & <Co>', 'unnamed' => lang('Inventory.reorderSupplierUnavailable')] as $scenario => $label) {
        $page = itemPage('edit', $scenario);
        checkItem($page->evaluate("string($select/option[@value='88' and @selected and @data-picker-retired and @hidden and not(@disabled)])") === $label
            && $page->evaluate('boolean(//input[@name="expected_quantity" and @value="5"] and //select[@name="status"]/option[@selected and @value="inactive"]
                and not(//select[@name="supplier_price_currency"]) and //a[@href="/inventory/41#suppliers"])'), "edit $scenario");
    }
}
echo "Inventory supplier forms passed EN/AR create, edit, dialog, validation, fallback, permission and history checks.\n";
