<?php
declare(strict_types=1);

// Render the overview body without a session, model or database.
define('APPPATH', dirname(__DIR__, 2).'/app/');
function helper(string $name): void {}
function asset_version(string $path): string { return 'fixture'; }
function base_url(string $path): string { return '/'.$path; }
function esc($text, string $context = 'html'): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
function lang(string $key): string {
    global $messages, $ui;
    return str_starts_with($key, 'UI.') ? ($ui[substr($key, 3)] ?? $key) : ($messages[substr($key, 7)] ?? $key);
}
final class OverviewFixture
{
    public function extend(string $name): void {}
    public function section(string $name): void {}
    public function endSection(): void {}
    public function render(array $plans): string
    {
        $checkedAt = '2026-12-28 09:00:00';
        $followUp = [['id'=>23, 'name'=>'<Clinic>', 'date'=>'2026-12-26', 'issue'=>'EXPIRED', 'target'=>'subscription']];
        $accessIssues = [['id'=>51, 'name'=>'Clinic C', 'issue'=>'Access', 'target'=>'access']];
        $deliveryIssues = [['id'=>42, 'name'=>'Clinic B', 'date'=>'2026-12-27', 'total'=>3]];
        $stats = ['mrr'=>1234.56];
        $chart_data = ['mrr_series'=>[['label'=>'Obsolete', 'value'=>9876.54]],
            'clinic_growth'=>array_map(fn($month) => ['label'=>sprintf('2026-%02d', $month), 'value'=>7], range(7, 12)),
            'activity_series'=>array_map(fn($day) => ['day'=>sprintf('2026-12-%02d', $day), 'total'=>8], range(1, 14)),
            'plan_distribution'=>$plans, 'status_breakdown'=>['active'=>10, 'suspended'=>2, 'trial'=>1]];
        ob_start();
        require APPPATH.'Views/control_plane/dashboard.php';
        return ob_get_clean();
    }
}
function checkOverview(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

foreach (['en','ar'] as $locale) {
    $messages = require APPPATH."Language/$locale/Studio.php";
    $ui = require APPPATH."Language/$locale/UI.php";
    $fixture = new OverviewFixture();
    $plans = array_map(fn($id) => ['label'=>"{$ui['cpPlans']} <{$id}> & Studio", 'value'=>$id + 1000], range(1, 225));
    $html = $fixture->render($plans);
    checkOverview(str_contains($html, esc($messages['pcFollowUp'])) && str_contains($html, '&lt;Clinic&gt;')
        && str_contains($html, '/controlplane/clinics/23#clinic-subscription')
        && str_contains($html, '/controlplane/clinics/42#clinic-support')
        && str_contains($html, '/controlplane/clinics/51#clinic-access')
        && str_contains($html, 'name="q"'), "Actionable follow-up in $locale");
    if (str_contains($html, 'Obsolete') || substr_count($html, esc($messages['platformMrr'])) !== 1
        || !str_contains($html, '$1,234.56')) throw new RuntimeException("Unexpected revenue display in $locale");
    foreach (['platformClinicGrowth','platformAuditVolume','platformPlanDistribution','platformClinicStatus'] as $key) {
        if (!str_contains($html, esc($messages[$key]))) throw new RuntimeException("Missing $key in $locale");
    }

    foreach ([0, 1, 14, 15, 225] as $size) {
        $case = "$locale ($size plans)";
        $document = new DOMDocument();
        $body = $size === count($plans) ? $html : $fixture->render(array_slice($plans, 0, $size));
        $document->loadHTML('<meta charset="utf-8">' . $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $plan = '//section[@data-trend="plan_distribution"]';
        $grid = '//div[@class="platform-trend-grid"]';
        $status = "$grid/section[1]";
        checkOverview(trim($xpath->evaluate("string($status/h3)")) === $messages['platformClinicStatus']
            && $xpath->query("$status/dl/div")->length === 3, "Clinic status must lead trends in $case");
        checkOverview($xpath->query("$grid//details")->length === (int) ($size > 14)
            && $xpath->query("$grid//table")->length === 3 && !$xpath->query("$grid//a")->length,
            "Unexpected disclosure, table or link in $case");
        if ($size > 14) {
            $summary = "$plan/details[not(@open) and .//table]/summary";
            checkOverview(str_contains($xpath->evaluate("string($summary/h3)"), $messages['platformPlanDistribution'])
                && str_contains($xpath->evaluate("string($summary)"), $ui['cpPlans'])
                && $xpath->evaluate("string($summary//bdi)") === (string) $size, "Missing disclosure title or count in $case");
        }
        if (!$size) {
            checkOverview(trim($xpath->evaluate("string($plan/p)")) === $messages['emptyList'], "Hidden empty state in $case");
        }
        foreach (['clinic_growth'=>6, 'activity_series'=>14, 'plan_distribution'=>$size] as $key => $count) {
            $id = "platform-trend-$key";
            $region = "//section[@data-trend='$key']//div[@role='region' and @tabindex='0' and @aria-labelledby='$id']";
            $table = "$region/table[@aria-labelledby='$id']";
            $folded = $key === 'plan_distribution' && $size > 14;
            checkOverview($xpath->query("//*[@id='$id']")->length === 1 && $xpath->query($table)->length === 1
                && $xpath->query("$table/ancestor::details")->length === (int) $folded
                && !$xpath->query("$table/ancestor-or-self::*[@hidden]")->length
                && $xpath->query("$table/tbody/tr")->length === $count, "Missing rows or accessible label for $key in $case");
        }
        foreach ($xpath->query("$plan//tbody/tr") as $i => $row) {
            checkOverview($xpath->evaluate('string(td[1])', $row) === $plans[$i]['label']
                && $xpath->evaluate('string(td[2])', $row) === number_format($plans[$i]['value']), "Changed plan row $i in $case");
        }
    }
}
$css = file_get_contents(dirname(__DIR__, 2).'/public/assets/css/studio-platform-overview.css');
checkOverview((bool) preg_match('/@media print\s*\{[^@]*::details-content\s*\{[^}]*content-visibility:\s*visible/', $css),
    'Closed plan tables must be exposed for print');
echo "Control Plane overview EN/AR passed\n";
