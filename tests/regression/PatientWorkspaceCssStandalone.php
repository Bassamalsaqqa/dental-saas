<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
define('APPPATH', $root.'/app/');
require APPPATH.'Services/ChartEvidence.php';
$checks = 0;
function check(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
}
function source(string $path): string {
    return str_replace("\r\n", "\n", file_get_contents($path));
}
function section(string $text, string $start, string $end): string {
    $a = strpos($text, $start);
    $b = $a === false ? false : strpos($text, $end, $a);
    if ($b === false) throw new RuntimeException('Missing range '.$start.' to '.$end);
    return substr($text, $a, $b - $a);
}
$view = source(APPPATH.'Views/patient/show.php');
$legacy = source($root.'/public/assets/css/patient-workspace.css');
$active = source($root.'/public/assets/css/studio-patient-workspace.css');
// fb3cfd97 extracted CRLF lines and appended a single LF at EOF.
check(str_ends_with($legacy, "\n"), 'Legacy terminal newline');
$original = str_replace("\n", "\r\n", substr($legacy, 0, -1))."\n";
check(hash('sha256', $original) === '21a6b98e28852ffd4f9c095766364228bf77ef354d98346a57aaa84f687b49b6', 'Legacy extraction changed');
foreach ([$legacy, $active] as $css) {
    check(trim($css) !== '' && !preg_match('/odontogram|<\?|url\s*\(/i', $css), 'Empty or protected/dynamic CSS');
}
check(str_contains($view, <<<'HTML'
<link rel="stylesheet" href="<?= base_url('assets/css/studio-patient-workspace.css') ?>?v=<?= esc(asset_version('assets/css/studio-patient-workspace.css')) ?>">
HTML
) && !str_contains($view, 'assets/css/patient-workspace.css'), 'Active versioned stylesheet only');
foreach (['history_runtime','clinical_presentation_runtime','workspace_details'] as $name) {
    $path = 'Views/patient/partials/'.$name.'.php';
    check(str_contains($view, "include APPPATH.'".$path."'"), 'Connected '.$name);
    $partials[$name] = source(APPPATH.$path);
}
// Subranges from fb3cfd97 exclude retired preview metrics, SVG loader and editor logic.
$style = section($view, '    .patient-odontogram-mini-svg {', '</style>');
$fdi = section($view, '$getFDINumber = static function (', '$isRtl = !empty($is_rtl);');
check(hash('sha256', $style) === '0fa4535cc246b061015f27d73f2e8e349fbfd4da9e070a822b4d1a9c36891654', 'Mini chart style');
check(hash('sha256', $fdi) === '9cb8e86eb5c24587af72d2e5c18b6ca1f02afd853bc3a5f398e688b89b805f3a', 'FDI numbering');
$mini = section($partials['history_runtime'], 'const patientMiniOdontogramData =', '    // Global variables for filtering');
$full = section($partials['clinical_presentation_runtime'], '    // Odontogram functionality', '    function openToothModal(');
$flags = ' | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT';
check(substr_count($mini, $flags) === 1 && substr_count($full, $flags) === 5, 'All six JSON data slots hardened');
check(hash('sha256', str_replace($flags, '', section($mini, 'const patientMiniOdontogramData =', '        const conditionColors ='))) === 'd8b4bbd90901e2e5fd96e32a6169b5a555799104d1f3f2a044fdbe40cde1bb18', 'Original mini initialization');
check(hash('sha256', str_replace($flags, '', $full)) === '06a7bc75e8069fbe709b77ff4a2e0adf956c6cf6f693e2f016342f7de81013d4', 'Original chart data and numbering switch');
check(App\Services\ChartEvidence::template() !== '' && str_contains($view, '\App\Services\ChartEvidence::template()')
    && str_contains($partials['workspace_details'], '<?= $miniOdontogramInlineSvg ?>'), 'Pinned native chart connected');
foreach (['json_encode(\App\Services\ChartEvidence::COLORS)', 'json_encode(\App\Services\ChartEvidence::SHAPES)',
    "if (row.condition_type === 'healthy') continue", 'const key = Number(row.tooth_number);', "svg.querySelector('#tooth-' + key)", 'nativeShapes[(key - 1) % 8]',
    "overlay.setAttribute('fill', conditionColors[row.condition_type])", "overlay.setAttribute('opacity', '0.28')",
    'group.appendChild(overlay)'] as $contract) {
    check(str_contains($mini, $contract), 'Mini chart overlay '.$contract);
}
check(str_contains($partials['history_runtime'], 'initPatientMiniOdontogramPreview();'), 'Preview invoked');
echo json_encode(['status'=>'PASS','checks'=>$checks,'scope'=>'Legacy extraction, Studio delivery and protected chart ranges']), PHP_EOL;
