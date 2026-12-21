<?php
// CLI-only view fixture. Use --render ar drawer (or en studio) to inspect the form fields.
// The shared patient presenter does not distinguish lang() locale overrides.
use App\Libraries\TreatmentCatalog;

if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require APPPATH . 'Libraries/TreatmentCatalog.php';
require APPPATH . 'Services/ClinicalChargeLineService.php';

function lang($key, $args = [], $language = null) {
    static $files = [];
    [$file, $name] = explode('.', $key, 2);
    $language ??= $GLOBALS['locale'];
    $files[$language][$file] ??= require APPPATH . "Language/$language/$file.php";
    return $files[$language][$file][$name] ?? $key;
}
function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function old($key, $default = '') { return $default; }
function base_url($path) { return '/' . $path; }
function formatCurrency($amount) { return (string) $amount; }
function settings() {
    return new class {
        public function getCurrencySymbol() { return '₪'; }
        public function get($key, $default) { return $default; }
    };
}
function view($path, $data) {
    extract($data, EXTR_SKIP);
    ob_start();
    include APPPATH . "Views/$path.php";
    return ob_get_clean();
}
function checkCatalog($ok, $what) {
    if (!$ok) throw new RuntimeException($GLOBALS['locale'] . ' ' . $what);
}
function catalogFields($surface, $types, $selected, $record) {
    return view('treatment/partials/' . ($surface === 'drawer' ? '' : 'studio_') . 'form_fields', [
        'treatingDoctors' => [['user_id' => 1, 'name' => 'Demo']],
        'patients' => [['id' => 2, 'first_name' => 'Synthetic', 'last_name' => 'Patient']],
        'contextual' => true, 'treatment_types' => $types,
        'editing' => $record !== null, 'treatment' => ['id' => 3, 'treatment_type' => $record],
        'treatmentDraft' => $selected === '' ? [] : ['treatment_type' => $selected],
    ]);
}
function renderCatalog($surface, $types, $selected = '', $record = null) {
    $html = catalogFields($surface, $types, $selected, $record);
    $dom = new DOMDocument();
    $dom->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NONET);
    $xpath = new DOMXPath($dom);
    $select = '//select[@name="treatment_type"]';
    checkCatalog($xpath->evaluate("count($select)") === 1.0, 'single submitted value');
    checkCatalog($xpath->evaluate("boolean($select" . '[@required and @id="treatment_type" and @data-studio-local-picker'
        . ' and not(@data-search-url or @data-searchable-select) and option[1][@value=""]])'), 'native fallback');
    checkCatalog($xpath->evaluate('boolean(//label[@for="treatment_type"] and //span[@data-treatment-shortcuts and @hidden'
        . ' and @aria-labelledby="treatment-browse"]/span[@id="treatment-browse"])'), 'labels');
    $options = [];
    foreach ($xpath->query($select . '/option[@value!=""]') as $option) {
        $options[$option->getAttribute('value')] = [
            'label' => $option->textContent, 'alias' => $option->getAttribute('data-alias'),
            'group' => $option->getAttribute('data-procedure-group'),
        ];
    }
    $expected = $selected !== '' ? $selected : ($record === '' ? TreatmentCatalog::KEEP_UNKNOWN : $record);
    checkCatalog(array_keys($options) === array_keys($types), 'unchanged keys and order');
    checkCatalog($xpath->evaluate("string($select/option[@selected]/@value)") === (string) $expected, 'selection');
    return $options;
}

$types = TreatmentCatalog::forSelection();
if (($argv[1] ?? '') === '--render') {
    $locale = ($argv[2] ?? '') === 'ar' ? 'ar' : 'en';
    echo catalogFields($argv[3] ?? 'studio', $types, 'root_canal_molar', null);
    exit;
}
foreach (['en', 'ar'] as $locale) {
    $options = renderCatalog('drawer', $types, 'root_canal_molar');
    checkCatalog($options === renderCatalog('studio', $types, 'root_canal_molar'), 'drawer and Studio parity');
    renderCatalog('drawer', $types);
    renderCatalog('studio', $types);
    foreach ($types as $key => $english) {
        $arabic = lang('Treatment.procedures', [], 'ar')[$key];
        checkCatalog($options[$key]['label'] === TreatmentCatalog::displayName($key), "display $key");
        foreach ([$english, $arabic] as $alias) {
            checkCatalog(str_contains($options[$key]['alias'], $alias), "alias $key");
        }
    }
    foreach (TreatmentCatalog::legacy() as $key => $name) {
        $edit = renderCatalog('studio', $types + [$key => $name], '', $key);
        checkCatalog(!isset($types[$key]) && $edit[$key]['group'] === '', "legacy edit only $key");
        checkCatalog($edit[$key]['label'] === TreatmentCatalog::displayName($key), "legacy label $key");
        checkCatalog($locale === 'ar' ? str_contains($edit[$key]['label'], 'سابق') : $edit[$key]['label'] === $name,
            "legacy locale $key");
        checkCatalog(str_contains($edit[$key]['alias'], $name), "legacy search $key");
        checkCatalog(TreatmentCatalog::recordName(['treatment_name'=>'Custom name', 'treatment_type'=>$key]) === 'Custom name',
            "custom name preserved $key");
    }
    $unknown = [TreatmentCatalog::KEEP_UNKNOWN => TreatmentCatalog::nameFor('')] + $types;
    renderCatalog('studio', $unknown, '', '');
    renderCatalog('studio', $unknown, 'crown', '');
    $fixtures[$locale] = $options;
}
echo ($argv[1] ?? '') === '--json' ? json_encode($fixtures, JSON_THROW_ON_ERROR)
    : "Treatment catalog passed EN/AR drawer, Studio, validation and historical selection checks.\n";
