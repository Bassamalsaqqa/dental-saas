<?php
declare(strict_types=1);

// Render the overview body without a session, model or database.
define('APPPATH', dirname(__DIR__, 2).'/app/');
function helper(string $name): void {}
function asset_version(string $path): string { return 'fixture'; }
function base_url(string $path): string { return '/'.$path; }
function esc($text, string $context = 'html'): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
function lang(string $key): string {
    global $messages;
    return $messages[substr($key, 7)] ?? $key;
}
final class OverviewFixture
{
    public function extend(string $name): void {}
    public function section(string $name): void {}
    public function endSection(): void {}
    public function render(): string
    {
        $stats = ['mrr'=>1234.56];
        $chart_data = ['mrr_series'=>[['label'=>'Obsolete', 'value'=>9876.54]],
            'clinic_growth'=>[['label'=>'Dec', 'value'=>7]], 'activity_series'=>[['day'=>'Today', 'total'=>8]],
            'plan_distribution'=>[['label'=>'Synthetic', 'value'=>9]], 'status_breakdown'=>['active'=>10]];
        ob_start();
        require APPPATH.'Views/control_plane/dashboard.php';
        return ob_get_clean();
    }
}
foreach (['en','ar'] as $locale) {
    $messages = require APPPATH."Language/$locale/Studio.php";
    $html = (new OverviewFixture())->render();
    if (str_contains($html, 'Obsolete') || substr_count($html, esc($messages['platformMrr'])) !== 1
        || !str_contains($html, '$1,234.56')) throw new RuntimeException("Unexpected revenue display in $locale");
    foreach (['platformClinicGrowth','platformAuditVolume','platformPlanDistribution','platformClinicStatus'] as $key) {
        if (!str_contains($html, esc($messages[$key]))) throw new RuntimeException("Missing $key in $locale");
    }
}
echo "Control Plane overview EN/AR passed\n";
