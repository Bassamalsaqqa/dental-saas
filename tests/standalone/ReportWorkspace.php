<?php
declare(strict_types=1);

// php -n tests/standalone/ReportWorkspace.php. No application bootstrap or database.
namespace CodeIgniter { class Controller { protected $response; } }
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound(): self { return new self(); }
    }
}
namespace CodeIgniter\Database {
    class BaseBuilder {
        private bool $receiptDetail = false, $treatmentDetail = false, $earlier = false;
        public function where($key, $value) {
            if ($key === 'created_at <') $this->earlier = true;
            return $this;
        }
        public function __call($method, $arguments) { return $this; }
        public function fromSubquery($source) {
            $this->treatmentDetail = $source instanceof \App\Models\TreatmentModel;
            $this->receiptDetail = $source instanceof \App\Services\FinanceCashReadService;
            return $this;
        }
        public function first() { return ['id'=>71]; }
        public function findAll($limit = null) {
            return $limit === 300 ? [['id'=>71, 'first_name'=>'Sample &', 'last_name'=>'Test', 'patient_number'=>'P71', 'phone'=>'555000']] : [];
        }
        public function getRow() { return 0; }
        public function getResultArray() {
            if ($this->treatmentDetail) return [['id'=>8, 'patient_id'=>'crown',
                'treatment_type'=>'root_canal_molar', 'start_date'=>'2026-01-02', 'status'=>'active']];
            return $this->receiptDetail ? [['id'=>15, 'source_rank'=>0, 'transaction_id'=>'ReceiptSentinel',
                'patient_id'=>'Receipt Patient', 'payment_method'=>'cash', 'payment_status'=>'paid']] : [];
        }
        public function countAllResults() {
            if (\session()->fail) throw new \RuntimeException('Synthetic read failure');
            if ($this->earlier) return 17;
            return $this->receiptDetail || $this->treatmentDetail ? 1 : 42;
        }
    }
}
namespace App\Models {
    class PatientModel extends \CodeIgniter\Database\BaseBuilder {}
    class TreatmentModel extends \CodeIgniter\Database\BaseBuilder {
        private string $group = '';
        public function groupBy($key) { $this->group = $key; return $this; }
        public function findAll($limit = null) {
            return [[$this->group => $this->group === 'status' ? 'active' : 'root_canal_molar', 'count'=>1]];
        }
    }
}
namespace App\Services {
    class PlanGuard {
        public function reportGrants(int $clinic): array {
            \check($clinic === 31, 'same-tenant report grants');
            return ['finance'=>\session()->plan, 'export'=>\session()->exportPlan];
        }
        public function canAccessFinanceReports(int $clinic, bool $explicit = false): bool {
            \check($explicit, 'reports require explicit plan grant');
            return $this->reportGrants($clinic)['finance'];
        }
    }
    class FinanceCashReadService extends \CodeIgniter\Database\BaseBuilder {
        public function receiptKeys($clinic, $start, $end) {
            \check($clinic === 31, 'receipt tenant');
            \session()->financialReads++;
            return $this;
        }
        public function getRow() { return 8643.12; }
        public function getResultArray() { return [['period'=>'2026-01-01', 'total_amount'=>'6543.21']]; }
        public function comparisonInflow() { return 4321.23; }
        public function ledger() {
            return ['rows'=>[['event_source'=>'direct_transaction', 'id'=>15, 'signed_amount_base'=>6543.21,
                'currency'=>'USD', 'base_currency'=>'ILS', 'amount_original'=>2000, 'exchange_rate'=>'3.271605']]];
        }
        public static function filterEvents($rows) { return $rows; }
    }
    class FinanceObligationReadService {
        public function patientSnapshot($clinic, $end, $patient) {
            \check($clinic === 31 && $patient === 71, 'balance scope');
            \session()->financialReads++;
            return ['summary'=>['balance_due_total'=>7654.32, 'patients_with_balance'=>1],
                'top'=>[['patient_id'=>71, 'full_name'=>'BalanceSentinel', 'balance_due'=>7654.32]]];
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(1);
    define('APPPATH', __DIR__ . '/../../app/');
    require APPPATH . 'Controllers/BaseController.php';
    require APPPATH . 'Controllers/Reports.php';
    require APPPATH . 'Libraries/TreatmentCatalog.php';
    function check(bool $ok, string $case) { if (!$ok) throw new RuntimeException($case); }
    function session() { return $GLOBALS['fixture']; }
    function service($name) { return session(); }
    function redirect() { return session(); }
    function settings() { return session(); }
    function base_url($path) { return '/' . $path; }
    function current_url($full = false) { return '/reports' . ($full ? '?' . http_build_query(session()->query) : ''); }
    function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
    function formatDate($value) { return $value; }
    function formatCurrency($value) { return number_format((float) $value, 2, '.', '') . ' X'; }
    function lang($key, $vars = []) {
        $text = $GLOBALS['labels'][$key] ?? $key;
        foreach ($vars as $name => $value) $text = str_replace('{' . $name . '}', (string) $value, $text);
        return $text;
    }
    function log_message($level, $message) { session()->logs[] = $message; }
    function has_permission($module, $action) {
        return match ("$module:$action") {
            'finance:reports' => session()->permission,
            'reports:export' => session()->export,
            'finance:view', 'reports:view' => true,
            default => false,
        };
    }
    function view($name, $data) {
        extract($data);
        ob_start();
        try { include APPPATH . "Views/$name.php"; return ob_get_contents(); }
        finally { ob_end_clean(); }
    }
    final class Fixture extends App\Controllers\Reports {
        public bool $plan = true, $permission = true, $export = true, $exportPlan = true, $fail = false;
        public int $status = 200, $financialReads = 0;
        public array $query = [], $logs = [], $files = [];
        public function __construct() {
            $this->request = $this->response = $this;
            $this->planGuard = new App\Services\PlanGuard();
            $this->storageService = $this;
            $this->db = new CodeIgniter\Database\BaseBuilder();
            $this->treatmentModel = new App\Models\TreatmentModel();
            $this->patientModel = $this->appointmentModel = $this->examinationModel = new CodeIgniter\Database\BaseBuilder();
        }
        protected function isLoggedIn() { return true; }
        protected function hasPermission($module, $action) { return has_permission($module, $action); }
        public function get($key, $default = null) { return $key === 'active_clinic_id' ? 31 : $default; }
        public function getGet($key = null) { return $key === null ? $this->query : ($this->query[$key] ?? null); }
        public function getPost($key) { return $this->getGet($key); }
        public function getMethod() { return 'POST'; }
        public function storeReport($chunks, $name, $clinic, $format, bool $includesFinance) {
            check($clinic === 31 && $this->export && $this->exportPlan, 'permitted export');
            check($includesFinance === ($this->query['report_type'] === 'overview' && $this->permission && $this->plan),
                'attachment scope matches the authorized data');
            $this->files[] = implode('', iterator_to_array($chunks, false));
            return ['id'=>92];
        }
        public function to($url) { return $url; }
        public function getUri() { return $this; }
        public function getPath() { return '/reports'; }
        public function getCurrencySymbol() { return 'X'; }
        public function setStatusCode($code) { $this->status = $code; return $this; }
        public function setJSON($data) { return [$this->status, $data]; }
        protected function view(string $name, array $data = [], array $options = []): string {
            return view('reports/content', $data);
        }
    }
    function reportConfig(string $html): array {
        check(preg_match('/id="reports-ui-config">(.*?)<\/script>/s', $html, $match) === 1, 'report configuration');
        return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }
    function filters(string $html): array { return reportConfig($html)['filters']; }
    function checkFinanceLink(string $html, bool $allowed, ?array $period): void {
        $href = '/finance/reports' . ($period ? '?' . http_build_query([
            'start_date'=>$period['custom_from'], 'end_date'=>$period['custom_to'],
        ]) : '');
        check(substr_count($html, 'href="/finance/reports') === (int) $allowed, 'one permitted finance link');
        $beforeForm = strstr($html, '<form class="form-section report-filters"', true);
        check(str_contains($beforeForm, 'href="' . esc($href) . '"') === $allowed
            && str_contains($beforeForm, esc(lang('Studio.financialAnalysis'))) === $allowed,
            'finance navigation near heading with only complete applied dates');
    }
    foreach (['en', 'ar'] as $locale) {
        $labels = [];
        foreach (['TenantMisc', 'Studio', 'Finance', 'Treatment', 'UI', 'Examination'] as $file) {
            foreach (require APPPATH . "Language/$locale/$file.php" as $key => $label) $labels["$file.$key"] = $label;
        }
        $fixture = new Fixture();
        $fixture->query = ['report_type'=>'appointments', 'date_mode'=>'custom', 'date_range'=>'99',
            'custom_from'=>'2026-01-31', 'custom_to'=>'2026-01-01', 'patient_id'=>'71',
            'appointment_status'=>' CONFIRMED ', 'appointment_type'=>'Consultation', 'treatment_status'=>'active'];
        $html = $fixture->index();
        check(str_contains($html, 'selected>' . lang('TenantMisc.customDates') . '</option>'), 'custom period label');
        check(filters($html) === ['report_type'=>'appointments', 'date_mode'=>'custom', 'date_range'=>'30',
            'custom_from'=>'2026-01-01', 'custom_to'=>'2026-01-31', 'patient_id'=>71,
            'appointment_status'=>'confirmed', 'appointment_type'=>'consultation'], 'applied scope');
        $heading = strstr($html, '</header>', true);
        check(str_contains($heading, 'data-report-print') && str_contains($heading, 'HTML')
            && str_contains($heading, 'CSV') && !str_contains($heading, 'PDF'), 'actions and file labels');
        checkFinanceLink($html, true, filters($html));
        check(str_contains($html, 'href="/reports?report_type=patients&amp;date_mode=custom&amp;date_range=30'
            . '&amp;custom_from=2026-01-01&amp;custom_to=2026-01-31&amp;patient_id=71"'), 'switch reports with applied patient and dates');
        check(str_contains($heading, 'report-print-scope') && str_contains($heading, 'Sample &amp; Test · P71')
            && str_contains($heading, lang('Studio.confirmed')) && str_contains($heading, lang('Studio.type_consultation'))
            && !str_contains($heading, '555000') && !str_contains($heading, lang('TenantMisc.treatmentStatus')), 'applied print labels');
        $fixture->query = ['report_type'=>'treatments', 'treatment_type'=>'root_canal_molar', 'treatment_status'=>'active'];
        $html = $fixture->index();
        $config = reportConfig($html);
        $procedure = App\Libraries\TreatmentCatalog::displayName('root_canal_molar');
        $status = lang('Treatment.status_values')['active'];
        $content = strstr($html, '<script', true);
        check(substr_count($content, esc($procedure)) === 4 && substr_count($content, esc($status)) === 4
            && str_contains($content, '<span>crown</span>'), 'localized treatment filter, print scope, breakdown and detail without changing names');
        check($config['valueLabels']['treatment_type']['root_canal_molar'] === $procedure
            && $config['valueLabels']['treatment_type']['cleaning'] === lang('UI.treatCleaning')
            && $config['valueLabels']['status']['active'] === $status
            && $config['filters']['treatment_type'] === 'root_canal_molar' && $config['filters']['treatment_status'] === 'active',
            'paged labels and original filter keys');
        foreach ([[true,true], [false,true], [true,false], [false,false]] as [$permission, $plan]) {
            $fixture = new Fixture();
            $fixture->permission = $permission;
            $fixture->plan = $plan;
            $allowed = $permission && $plan;
            $fixture->query = ['date_mode'=>'custom', 'custom_from'=>'2026-01-01'];
            checkFinanceLink($fixture->index(), $allowed, null);
            check($fixture->status === 422 && !$fixture->financialReads, 'finance visibility on invalid dates');
            $fixture->status = 200;
            foreach (['patients','overview'] as $report) {
                $fixture->query = ['report_type'=>$report, 'date_range'=>'7', 'custom_from'=>'1999-01-01',
                    'patient_id'=>'71', 'compare_mode'=>'previous_period', 'can_access_finance_reports'=>'1'];
                $html = $fixture->index();
                $scope = filters($html);
                checkFinanceLink($html, $allowed, $scope);
                if ($report === 'overview') {
                    $heading = strstr($html, '</header>', true);
                    check(str_contains($heading, esc(lang('TenantMisc.previousPeriodLabel')))
                        && !str_contains($heading, 'P71'), 'clinic comparison print scope');
                }
                check(str_contains($html, 'data-report-print') && str_contains($html, 'data-report-export'), 'nonfinancial actions');
                check(str_contains($html, 'data-report-table="' . ($report === 'patients' ? 'patients' : 'overview_examinations') . '"'),
                    'nonfinancial details retained');
                $sensitive = $report === 'patients'
                    ? ['BalanceSentinel', '7654.32 X', lang('TenantMisc.patientsWithBalance'), lang('TenantMisc.patientBalanceTitle')]
                    : ['ReceiptSentinel', 'Receipt Patient', 'overview_finance_transactions', '6543.21 X', '8643.12 X',
                        '4321.23 X', lang('Finance.moneyReceived')];
                foreach ($sensitive as $value) check(str_contains($html, esc($value)) === $allowed, "print scope $value");
                [$status, $chart] = $fixture->getChartData();
                check($status === 200 && isset($chart['_detail_tables']), 'chart data available');
                check(in_array('overview_finance_transactions', array_column($chart['_detail_tables'], 'id'), true)
                    === ($allowed && $report === 'overview'), 'chart columns and counts');
                if ($report === 'patients') {
                    check($chart['new_vs_returning'] === ['new'=>42,'returning'=>17], 'registration windows unchanged');
                    check(preg_match('/<section class="reports-summary".*?<\/section>/s', $html, $summary) === 1, 'patient summary');
                    $during = lang('TenantMisc.registeredDuringPeriod');
                    $before = lang('TenantMisc.registeredBeforePeriod');
                    check(!str_starts_with($during, 'TenantMisc.') && !str_starts_with($before, 'TenantMisc.')
                        && str_contains($summary[0], '<strong>42</strong><span>' . esc($during))
                        && str_contains($summary[0], '<strong>17</strong><span>' . esc($before))
                        && substr_count($summary[0], '<strong>') === ($allowed ? 3 : 2)
                        && !str_contains($summary[0], lang('TenantMisc.returning')), 'two distinct registration cohorts');
                    foreach (['financial_snapshot','top_balance_patients'] as $key) {
                        check(array_key_exists($key, $chart) === $allowed, "patient chart $key");
                    }
                } else {
                    check($chart['summary']['new_patients'] === 42 && $chart['comparison']['summary']['new_patients'] === 42,
                        'nonfinancial overview and comparison');
                    foreach (['total_revenue','revenue_this_period'] as $key) {
                        check(array_key_exists($key, $chart['summary']) === $allowed, "overview chart $key");
                    }
                    check(array_key_exists('monthly_revenue', $chart['charts']) === $allowed
                        && array_key_exists('revenue_this_period', $chart['comparison']['summary']) === $allowed, 'chart series and comparison');
                }
                check($scope['date_mode'] === 'custom' && $scope['custom_from'] === date('Y-m-d', strtotime('-6 days'))
                    && $scope['custom_to'] === date('Y-m-d') && isset($scope['patient_id']) === ($report === 'patients'), 'seven inclusive days');
            }
            foreach (['pdf','csv','excel'] as $format) {
                $fixture->query = $scope + ['format'=>$format];
                check($fixture->export() === '/file/download/92', 'overview export');
                $file = end($fixture->files);
                check(str_contains($file, 'New Patients') && str_contains($file, '42.00'), 'export activity retained');
                foreach (['Revenue', '6543.21', '8643.12'] as $value) {
                    check(str_contains(str_replace(',', '', $file), $value) === $allowed, "export $format $value");
                }
            }
            $fixture->query = $scope + ['table_id'=>'overview_finance_transactions', 'drill_table'=>'overview_finance_transactions',
                'drill_query'=>'jan 2026', 'can_access_finance_reports'=>'1'];
            [$status, $detail] = $fixture->getDetailData();
            if ($allowed) {
                check($status === 200 && $detail['rows'][0]['transaction_id'] === 'ReceiptSentinel'
                    && $detail['rows'][0]['total_amount'] === 6543.21 && $detail['rows'][0]['currency'] === 'USD'
                    && $detail['rows'][0]['base_currency'] === 'ILS' && $detail['rows'][0]['exchange_rate'] === '3.271605',
                    'entitled receipt evidence');
                continue;
            }
            check($status === 404 && $detail === ['error'=>'DETAIL_TABLE_NOT_FOUND'] && !$fixture->financialReads,
                'concealed receipt table and no financial reads');
            $fixture->status = 200;
            $fixture->query = ['report_type'=>'finance'];
            try { $fixture->index(); throw new RuntimeException('Expected concealed denial'); }
            catch (CodeIgniter\Exceptions\PageNotFoundException) {}
            check(!$fixture->logs && $fixture->status === 200, 'denial bypasses failure handling');
        }
        $fixture = new Fixture();
        foreach ([[true,true], [true,false], [false,true], [false,false]] as [$fixture->export, $fixture->exportPlan]) {
            $html = $fixture->index();
            check(str_contains($html, 'data-report-export') === ($fixture->export && $fixture->exportPlan)
                && str_contains($html, 'data-report-print'), 'export permission and independent export plan');
        }
        foreach ([7,30,90,365] as $days) {
            $fixture->query = ['date_range'=>(string) $days, 'compare_mode'=>'previous_period'];
            [, $chart] = $fixture->getChartData();
            $window = $chart['_filters'];
            $today = new DateTimeImmutable('today');
            foreach (['end_date'=>0, 'start_date'=>$days-1, 'compare_end_date'=>$days, 'compare_start_date'=>2*$days-1] as $key=>$offset) {
                check($window[$key] === $today->modify("-$offset days")->format('Y-m-d'), "inclusive $days $key");
            }
        }
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        foreach ([['2026-03-05','2026-03-11','2026-02-26','2026-03-04'],
            ['2024-03-01','2024-03-01','2024-02-29','2024-02-29']] as [$from,$to,$priorFrom,$priorTo]) {
            $fixture->query = ['date_mode'=>'custom','custom_from'=>$from,'custom_to'=>$to,'compare_mode'=>'previous_period'];
            [, $chart] = $fixture->getChartData();
            check($chart['_filters']['compare_start_date'] === $priorFrom && $chart['_filters']['compare_end_date'] === $priorTo,
                'calendar comparison including DST and leap days');
        }
        date_default_timezone_set($zone);
        $fixture = new Fixture();
        foreach ([['custom_from'=>'2026-02-12'], ['date_range'=>'', 'custom_to'=>'2026-02-12'],
            ['report_type'=>'finance','start_date'=>'2026-02-12'], ['report_type'=>'finance','date_mode'=>'custom','custom_to'=>'2026-02-12']] as $query) {
            $fixture->query = $query;
            $fixture->status = 200;
            $html = $fixture->index();
            check($fixture->status === 422 && str_contains($html, 'value="2026-02-12"') && !str_contains($html, 'reports-ui-config')
                && !str_contains($html, 'reports-summary') && !$fixture->financialReads, 'incomplete direct period');
            checkFinanceLink($html, true, null);
            if (isset($query['report_type'])) check(str_contains($html, 'name="report_type" value="finance"'), 'legacy correction target');
        }
        $fixture->query = ['report_type'=>'finance','date_mode'=>'custom','start_date'=>'2026-02-01','end_date'=>'2026-02-07'];
        check($fixture->index() === '/finance/reports?start_date=2026-02-01&end_date=2026-02-07', 'legacy explicit dates');
        $fixture->query = ['report_type'=>'finance','date_range'=>'7'];
        check($fixture->index() === '/finance/reports?start_date=' . date('Y-m-d', strtotime('-6 days')) . '&end_date=' . date('Y-m-d'),
            'legacy seven days');
        $fixture = new Fixture();
        $fixture->query = ['date_mode'=>'custom', 'custom_from'=>'28/02/2024', 'custom_to'=>'29/02/2024'];
        $dates = filters($fixture->index());
        check($dates['custom_from'] === '2024-02-28' && $dates['custom_to'] === '2024-02-29', 'configured date input');
        foreach ([['custom_from'=>'2026-02-12'], ['custom_to'=>'2026-02-12'], [],
            ['custom_from'=>'2026-02-12','custom_to'=>'2026-02-30'], ['custom_from'=>[], 'custom_to'=>'2026-02-12']] as $dates) {
            $fixture = new Fixture();
            $fixture->query = ['report_type'=>'appointments','date_mode'=>'custom','patient_id'=>'71',
                'appointment_status'=>'confirmed','compare_mode'=>'previous_period'] + $dates;
            $html = $fixture->index();
            $message = lang('TenantMisc.reportDatesRequired');
            check($fixture->status === 422 && !str_starts_with($message, 'TenantMisc.') && str_contains($html, esc($message))
                && str_contains($html, 'aria-invalid="true"') && str_contains($html, 'class="report-options" open')
                && str_contains($html, 'value="71" selected') && str_contains($html, 'value="confirmed" selected')
                && (!$dates || str_contains($html, 'value="2026-02-12"'))
                && !preg_match('/reports-summary|data-report-(export|print)|<table/', $html), 'correctable custom dates and retained scope');
            checkFinanceLink($html, true, null);
            foreach (['getChartData','getDetailData','export'] as $action) {
                $fixture->status = 200;
                [$status, $error] = $fixture->{$action}();
                check($status === 422 && $error === ['error'=>$message] && !$fixture->files && !$fixture->logs, "invalid dates $action");
            }
        }
        foreach (['PAT20260071', '0', '71other', -1, ['71']] as $invalid) {
            $invalidReport = new Fixture();
            $invalidReport->query = ['report_type'=>'examinations', 'patient_id'=>$invalid];
            $message = lang('TenantMisc.reportPatientRequired');
            $html = $invalidReport->index();
            check($invalidReport->status === 422 && str_contains($html, esc($message))
                && !preg_match('/reports-summary|data-report-(export|print)|<table/', $html), 'malformed patient scope');
            foreach (['getChartData', 'getDetailData', 'export'] as $action) {
                $invalidReport->status = 200;
                check($invalidReport->{$action}() === [422, ['error'=>$message]] && !$invalidReport->files,
                    "invalid patient stops $action");
            }
        }
        $fixture = new Fixture();
        $fixture->query = ['report_type'=>'appointments', 'patient_id'=>'71', 'date_range'=>'90', 'appointment_status'=>'confirmed'];
        $fixture->fail = true;
        $html = $fixture->index();
        check($fixture->status === 503 && $fixture->logs === ['REPORT_LOAD_FAILED'], 'failure status and log');
        check(str_contains($html, esc(lang('TenantMisc.reportLoadFailed'))) && str_contains($html, 'href="' . esc(current_url(true)) . '"')
            && !preg_match('/reports-summary|reports-ui-config|data-report-|<table|Synthetic read failure/', $html), 'friendly retry only');
    }
    echo "EN/AR registration cohorts, print labels, localized treatments, dated finance navigation, finance data and export gates, inclusive periods, 422 corrections and 503 retries passed\n";
}
