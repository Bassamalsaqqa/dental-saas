<?php
declare(strict_types=1);

// Fresh CLI process. Exercise the actual review view and its unwrapped permission checker.
if (PHP_SAPI !== 'cli') exit(1);
define('APPPATH', __DIR__ . '/../../app/');
require APPPATH . 'Services/ContractPresentation.php';
require APPPATH . 'Services/ChartEvidence.php';
function has_permission($module, $action): bool
{
    if ([$module, $action] !== ['patients', 'edit']) throw new LogicException('Unexpected permission');
    if ($GLOBALS['allowed'] === null) throw new RuntimeException('Unavailable');
    return $GLOBALS['allowed'];
}
function session($key) { return null; }
function helper($name) {}
function asset_version($path) { return '1'; }
function base_url($path) { return '/' . $path; }
function workflow_back($path) { return base_url($path); }
function workflow_context_url($path) { return base_url($path); }
function csrf_field() { return '<input name="csrf" value="fixture">'; }
function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function lang($key)
{
    [$file, $label] = explode('.', $key, 2);
    return $GLOBALS['labels'][$file][$label] ?? throw new LogicException("Missing $key");
}

final class ReviewFixture
{
    public function extend($layout) {}
    public function section($name) {}
    public function endSection() {}
    public function render(array $state, bool $signature_enabled, ?array $signature): string
    {
        $contract = ['id'=>11] + $state;
        $patient = ['id'=>13, 'first_name'=>'Test', 'last_name'=>'مثال'];
        $revision = 'reviewed';
        ob_start();
        require APPPATH . 'Views/contracts/show.php';
        return ob_get_clean();
    }
}

$passed = $failed = 0;
$view = new ReviewFixture();
$draft = ['status'=>'draft'];
$evidence = ['signer_name'=>'Signer', 'signature_data'=>'data:image/png;base64,original'];
foreach (['en', 'ar'] as $locale) {
    foreach (['Studio', 'Kiosk'] as $file) $labels[$file] = require APPPATH . "Language/$locale/$file.php";
    if (($argv[1] ?? '') === '--render') {
        if (($argv[2] ?? '') !== $locale) continue;
        $allowed = true;
        echo $view->render($draft, true, null);
        exit;
    }
    foreach ([
        // Permission, signature entitlement, contract, evidence, expected edit and sign controls.
        'editor'=>[true, true, $draft, null, true, true],
        'signing disabled'=>[true, false, $draft, null, true, false],
        'viewer'=>[false, true, $draft, null, false, false],
        'viewer signing disabled'=>[false, false, $draft, null, false, false],
        'permission failure'=>[null, true, $draft, null, false, false],
        'unknown status'=>[true, true, [], null, false, false],
        'partial link'=>[true, true, $draft + ['signed_attachment_id'=>29], null, false, false],
        'existing signature'=>[true, true, $draft, $evidence, false, false],
        'signed viewer'=>[false, false, ['status'=>'signed', 'signed_attachment_id'=>29], $evidence, false, false],
    ] as $case=>[$allowed, $feature, $state, $signature, $edit, $sign]) {
        $html = $view->render($state, $feature, $signature);
        $ok = str_contains($html, '/contracts/11/edit') === $edit
            && str_contains($html, 'id="signatureForm"') === $sign
            && str_contains($html, 'id="signatureCanvas"') === $sign
            && str_contains($html, '/contracts/11/print')
            && str_contains($html, $evidence['signature_data']) === (bool) $signature;
        if ($sign) {
            foreach (['/contracts/11/sign', 'name="csrf"', 'value="reviewed"', esc(lang('Studio.crSign')),
                esc(lang('Kiosk.msgSignatureRequired')), 'role="alert"'] as $part) $ok = $ok && str_contains($html, $part);
        }
        if ($ok) ++$passed;
        else { ++$failed; echo "$locale failed $case\n"; }
    }
}
echo "Contract review $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
