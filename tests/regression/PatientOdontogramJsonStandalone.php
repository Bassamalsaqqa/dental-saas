<?php
declare(strict_types=1);
/** Owner-authorized serialization boundary only. No chart code, assets, DB or snapshots mutate. */
if (PHP_SAPI !== 'cli') { exit(2); }
$partials = __DIR__ . '/../../app/Views/patient/partials/';
require $partials.'../../../Services/ChartEvidence.php';
function session($key) { return null; }
function lang($key) { return $key; }
function esc($value, $context = 'html') { return htmlspecialchars($value, ENT_QUOTES); }
$payload = '</script><img src=x onerror="window.chartInjected=1"><script>window.chartInjected=2</script>';
$odontogram = [['tooth_number'=>12,'condition_type'=>$payload,'condition_description'=>$payload,'treatment_notes'=>$payload,'treatment_status'=>$payload,'treatment_date'=>$payload]];
ob_start();
require $partials.'history_runtime.php';
require $partials.'clinical_presentation_runtime.php';
$rendered = ob_get_clean();
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void { if (!$ok) { throw new RuntimeException($message); } ++$checks; };
$check(substr_count($rendered, '</script>') === substr_count($rendered, '<script>'), 'All script boundaries intact');
$check(!str_contains(strtolower($rendered), '<img'), 'No injected HTML element');
$check(!str_contains($rendered, 'let odontogramData') && !str_contains($rendered, 'updateTooth('), 'No disconnected chart editor');
$check(substr_count($rendered, 'const patientMiniOdontogramData =') === 1, 'No duplicate chart payload');
$check(preg_match('/const patientMiniOdontogramData = (.+);/', $rendered, $match) === 1, 'Protected preview data');
$javascript = $match[0];
$check(!str_contains(strtolower($javascript), '</script'), 'No termination in chart payload');
$decoded = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$check($decoded === $odontogram, 'Mini chart retains exact original evidence values');
foreach (['condition_type','condition_description','treatment_notes','treatment_status','treatment_date'] as $field) {
    $check($decoded[0][$field] === $payload, $field . ' exact decode retained');
}
$check($decoded[0]['tooth_number'] === 12, 'Stable tooth identity unchanged');
$result=['status'=>'PASS','checks'=>$checks,'scope'=>'Actual protected JSON template evaluated with synthetic script-breakout payload; original decoded values and tooth identity unchanged'];
if (in_array('--browser-fixture', $argv, true)) {
    $result['html']='<!doctype html><meta charset="utf-8"><script>'.$javascript.' window.chartFixture={mini:patientMiniOdontogramData};</script>';
    $result['expected']=$odontogram;
}
echo json_encode($result,JSON_THROW_ON_ERROR),PHP_EOL;
