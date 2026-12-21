<?php
declare(strict_types=1);

// Synthetic renders only. No framework bootstrap, session, storage or database.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
foreach (['ChartEvidence', 'PatientWorkspaceTimelinePresenter', 'FinanceDocumentSummary', 'FinanceWebMoney', 'ProviderCurrencySummary'] as $class) {
    require APPPATH . "Services/$class.php";
}

function helper($name) {}
function has_permission($module, $action) { return false; }
function asset_version($path) { return 'fixture'; }
function base_url($path) { return '/' . $path; }
function workflow_back($path) { return base_url($path); }
function csrf_field() { return ''; }
function formatDate($value) { return $value; }
function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function lang($key) {
    [$group, $name] = explode('.', $key, 2);
    return $GLOBALS['labels'][$group][$name] ?? throw new RuntimeException("Missing $key");
}
function service($name) {
    return new class {
        public function getLocale() { return $GLOBALS['locale']; }
    };
}
class ClinicalView
{
    public function extend($layout) {}
    public function section($name) {}
    public function endSection() {}
    public function render(string $template, array $data): string
    {
        $locale = $GLOBALS['locale'];
        $is_rtl = $locale === 'ar';
        extract($data, EXTR_SKIP);
        ob_start();
        require APPPATH . "Views/$template.php";
        return ob_get_clean();
    }
}
function view($name, $data = []) { return (new ClinicalView())->render($name, $data); }
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($GLOBALS['locale'] . ' ' . $message);
}

foreach (['en', 'ar'] as $locale) {
    foreach (['Finance', 'Examination', 'Studio', 'UI'] as $group) {
        $labels[$group] = require APPPATH . "Language/$locale/$group.php";
    }
    $identity = ['patientName' => 'نور <Test>', 'patientNumber' => 'P-009', 'examinationReference' => 'EX-827'];
    $confirm = view('examination/confirm_print', $identity + ['printPath' => 'examination/7', 'archiveUnavailable' => false]);
    $unavailable = view('examination/confirm_print', $identity + ['printPath' => 'examination/7', 'archiveUnavailable' => true]);
    foreach ($identity as $value) {
        check(str_contains($confirm, '<bdi>' . esc($value) . '</bdi>'), 'Missing isolated print identity');
        check(!str_contains($unavailable, esc($value)), 'Identity exposed on unavailable archive');
    }
    check(str_contains($confirm, 'name="print_request"') && !str_contains($unavailable, '<form'), 'Print action boundary');

    $list = view('odontogram/list');
    foreach (['3:desc'=>'chartAgeAsc', '3:asc'=>'chartAgeDesc', '4:desc'=>'chartVisitRecent'] as $order => $key) {
        check(str_contains($list, '<option value="' . $order . '">' . esc(lang('Studio.' . $key)) . '</option>'), $key);
    }
    preg_match('~id="chart-directory-config">(.+?)</script>~', $list, $match);
    $config = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    check($config['rtl'] === ($locale === 'ar'), 'Directory locale');
    foreach (['chartVisitRecent', 'chartLastVisit', 'chartNever'] as $key) {
        $label = lang('Studio.' . $key);
        check(str_contains($label, $locale === 'ar' ? 'موعد' : 'appointment'), $key);
        if ($key !== 'chartVisitRecent') check($config['labels'][$key] === $label, 'Missing card label');
    }

    $facts = [
        ['tooth_number'=>1, 'condition_type'=>'cavity', 'condition_description'=>'Description <A>',
            'treatment_notes'=>"Line one\nسطر", 'treatment_status'=>'needs_attention'],
        ['tooth_number'=>2, 'condition_type'=>'bridge', 'treatment_status'=>'old_<status>'],
        ['tooth_number'=>3, 'condition_type'=>'healthy', 'treatment_status'=>'completed', 'treatment_notes'=>'Baseline'],
    ];
    $history = view('patient/odontogram_versions', ['patient'=>['id'=>7],
        'selected_snapshot'=>['id'=>5, 'snapshot_json'=>json_encode($facts, JSON_THROW_ON_ERROR)]]);
    $visible = explode('<script>', $history)[0];
    foreach ([lang('Studio.chartNeedsAttention'), lang('Studio.chartCompleted'), 'Description &lt;A&gt;',
        'Line one', 'سطر', 'old_&lt;status&gt;', 'Baseline'] as $value) {
        check(str_contains($visible, $value), "Missing chart evidence $value");
    }

    $clinic = ['name'=>'Test', 'address'=>'القدس & Test', 'phone'=>'+970 000', 'email'=>'a@example.test', 'website'=>'example.test'];
    $finance = ['transaction_type'=>'invoice', 'transaction_id'=>'I-1', 'amount'=>42, 'discount_amount'=>0, 'tax_amount'=>0,
        'payment_status'=>'pending', 'payment_method'=>'cash', 'description'=>'Test', 'service_details'=>'', 'notes'=>''];
    foreach (['in_progress'=>lang('Examination.status_in_progress'), 'old_<state>'=>'old_&lt;state&gt;'] as $status => $expected) {
        $examination = ['id'=>7, 'examination_id'=>'EX-827', 'created_at'=>'2026-01-02', 'examination_notes'=>'Note', 'status'=>$status];
        $document = view('finance/invoice', compact('clinic', 'finance', 'examination') + ['patient'=>null, 'booked_unit'=>'ILS']);
        check(str_contains($document, '<bdi>' . $expected . '</bdi>'), 'Linked examination status');
        check(str_contains($document, esc($clinic['address'])), 'Missing address');
        foreach (['phone', 'email', 'website'] as $field) {
            check(str_contains($document, '<bdi dir="ltr">' . esc($clinic[$field]) . '</bdi>'), $field);
        }
    }
}
echo "Clinical presentation passed in English and Arabic.\n";
