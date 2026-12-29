<?php
namespace App\Models {
    class AppointmentModel { function getNextAppointmentForPatient() { return null; } }
}
namespace App\Services {
    class ClinicalVersions { function page() { return null; } }
    class PlanGuard { function isFeatureEnabled() { return false; } }
    class ExaminationNoteGovernanceService {
        function printableNote($clinic, $exam) { return [$exam, null, []]; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit(2);
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_WARNING | E_NOTICE);
function ui_initials() { return "QA"; }
$query = $argv[2] ?? '';
define('PATIENT_HISTORY_FIXTURE', true);
define('ENVIRONMENT', 'testing');
require __DIR__.'/../../standalone/PatientDocuments.php';
require APPPATH.'Services/ExaminationError.php';
require APPPATH.'Services/ReceiptReplacement.php';
require APPPATH.'Services/InvoicePickerState.php';
require APPPATH.'Controllers/Examination.php';
require APPPATH.'Controllers/TreatmentContracts.php';
require_once APPPATH.'Libraries/TreatmentCatalog.php';
require APPPATH.'Services/ClinicalChargeLineService.php';

// The driver holds one synthetic session in memory across CLI renders.
$path = $argv[4] ?? '';
$historySession = new class {
    public array $temp = [];
    function get($key) { return ['active_clinic_id'=>1, 'user_id'=>7][$key] ?? null; }
    function getFlashdata() { return null; }
    function getTempKeys() { return array_keys($this->temp); }
    function getTempdata($key) { return $this->temp[$key] ?? null; }
    function set($key, $value) { $this->temp[$key] = $value; }
    function setTempdata($key, $value, $ttl) { $this->temp[$key] = $value; }
    function removeTempdata($key) { unset($this->temp[$key]); }
};
if ($path !== '') {
    $historySession->temp = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    ob_start();
}
$permissionMode = ($argv[3] ?? '') === 'restricted' ? 'none' : 'history-view';
$reviewScripts = '';
$contracts = ($argv[3] ?? '') === 'contracts';
$agreements = new DocumentRows([['id'=>5, 'clinic_id'=>1, 'patient_id'=>101, 'examination_id'=>4, 'created_at'=>'2023-11-14',
    'notes'=>'rare موعد', 'currency'=>'ILS', 'total_cost'=>'120', 'status'=>'draft']]);
$controller = new DocumentController(new DocumentRows([]), $agreements, $contracts);
$history = new App\Services\PatientWorkspaceHistoryService();
parse_str($query, $controller->query);
if ($path === '/examination/4' || $path === '/contracts/5') {
    // Run the destination controller (including BaseController's sanitizer) and its actual Back link.
    trait RecordFixture {
        function getGet($key) { return $GLOBALS['controller']->getGet($key); }
        function where(...$args) { return $this; }
        function orderBy(...$args) { return $this; }
        protected function view(string $name, array $data = [], array $options = []): string {
            return view($name, $data + ['is_rtl'=>$GLOBALS['locale'] === 'ar']);
        }
    }
    class HistoryExam extends App\Controllers\Examination {
        use RecordFixture;
        function __construct() {
            $this->request = $this->examinationModel = $this->treatmentModel = $this->odontogramModel = $this;
            $this->noteGovernanceService = new App\Services\ExaminationNoteGovernanceService();
            $this->contractModel = new DocumentRows([]);
        }
        function visibleForClinic(int $clinic) {
            if ($clinic !== 1) throw new RuntimeException('Wrong examination clinic');
            return $this;
        }
        function select(...$args) { return $this; }
        function join(...$args) { return $this; }
        function first() { return ['id'=>4, 'chief_complaint'=>'rare موعد', 'examination_date'=>'2023-11-14'] + $GLOBALS['examination']; }
        function getTreatmentsByExamination() { return []; }
        function getEffectiveOdontogramForExamination() { return []; }
        function buildStatsFromRows() { return []; }
        function getConditionTypes() { return []; }
        function getToothPositions() { return []; }
    }
    class HistoryContract extends App\Controllers\TreatmentContracts {
        use RecordFixture;
        function __construct() {
            $this->request = $this->contractModel = $this->planGuard = $this->examinationModel = $this->patientModel = $this->itemModel =
                $this->snapshotModel = $this->signatureModel = $this->contractSigningService = $this->odontogramModel = $this;
        }
        function withCreator($clinic, $id) { return $this->findByClinic($clinic, $id); }
        function find($id) { return $id === 4 ? ['id'=>4, 'patient_id'=>101] : null; }
        function findByClinic($clinic, $id) {
            return $id === 101 ? $GLOBALS['patient'] : ['id'=>5,'patient_id'=>101,'status'=>'draft','examination_id'=>4];
        }
        function assertFeature() {}
        function isFeatureEnabled() { return false; }
        function findAll() { return []; }
        function first() { return null; }
        function immutableConsentFingerprint() { return 'synthetic'; }
        function getConditionTypes() { return []; }
    }
    $html = $path === '/examination/4' ? (new HistoryExam())->show(4) : (new HistoryContract())->show(5);
} else {
$history::$events = [];
$related = ($argv[3] ?? '') === 'related';
$count = $related ? 7 : (($controller->query['fixture'] ?? '') === 'short' ? 100 : 450);
for ($i=$count; $i>0; --$i) {
    $rank = $related ? ([7=>1, 6=>2][$i] ?? 0) : ($contracts && $i === 5 ? 4 : 0);
    $history::$events[] = ['id'=>$i, 'event_type'=>$history::TYPES[$rank], 'source_rank'=>$rank,
        'source_order'=>0, 'event_at'=>gmdate('Y-m-d H:i:s', 1700000000 + $i)];
}
$history::$calls = [];
$data = $controller->read(101);
if ($related) {
    $data['workspace_history']['same_day']['2023-11-14'] = [
        'examinations'=>[['id'=>4, 'label'=>'Exam 4']], 'treatments'=>[['id'=>6, 'label'=>'Filling']],
    ];
}
$data["patient"] += ["medical_history"=>"","allergies"=>"","notes"=>""];
$data['workspace_history']['summary'] += ['counts'=>['examinations'=>$count], 'next_appointment'=>null,
    'active_treatments'=>0, 'clinical_billing'=>['open_count'=>0,'paid_count'=>0,'unpaid_count'=>0]];
$data['is_rtl'] = $locale === 'ar';
// Supply synthetic ledger rows at the view boundary only.
if (in_array($argv[3] ?? '', ['ledger', 'receipt-editor', 'receipt-viewer'], true)) {
    $data['defer_ledger'] = false;
}
if (($argv[3] ?? '') === 'ledger') {
    // This reader switches between examination history and the paged ledger.
    $permissionMode = 'history-ledger';
    $data['money_trail']['summary']['provider_currency_summary'] = App\Services\ProviderCurrencySummary::summarize([]);
    foreach (range(1, 101) as $id) {
        $data['finances'][] = ['id'=>$id, 'invoice_number'=>'DEMO-'.$id, 'transaction_type'=>'invoice',
            'transaction_date'=>'2023-11-14', 'description'=>'Sample '.$id, 'total_amount'=>$id, 'payment_status'=>'paid'];
    }
}
if (in_array($argv[3] ?? '', ['receipt-editor', 'receipt-viewer'], true)) {
    $permissionMode = $argv[3] === 'receipt-editor' ? 'finance-editor' : 'finance-view';
    $data['receipt_corrections_enabled'] = $data['correction_extended'] = true;
    $data['correction_actor'] = 7;
    $payment = ['transaction_type'=>'payment', 'transaction_date'=>'2023-11-14', 'payment_status'=>'paid',
        'total_amount'=>'20.00', 'booked_currency'=>'ILS', 'payment_method'=>'cash'];
    $data['finances'] = [
        ['id'=>21, 'transaction_id'=>'ACTIVE', 'standalone_receipt'=>['currency'=>'ILS',
            'net_base'=>'20.00', 'allocated_base'=>'20.00', 'allocated_invoices'=>[19], 'available_base'=>'0.00']] + $payment,
        ['id'=>22, 'transaction_id'=>'VOIDED', 'standalone_receipt'=>['currency'=>'ILS',
            'net_base'=>'0.00', 'void_base'=>'20.00']] + $payment,
    ];
    $data['finance_settlements'] = [['finance_id'=>22, 'id'=>32, 'type'=>'void', 'amount'=>'20.00', 'booked_unit'=>'ILS']];
    $data['patient_account']['receipt_credits'] = [21=>0];
    $data['patient_account']['allocation_targets'] = [20=>true];
    $data['money_trail'] = ['has_records'=>true, 'finance_rows'=>$data['finances'],
        'summary'=>['provider_currency_summary'=>App\Services\ProviderCurrencySummary::summarize([])]];
}
$html = view('patient/show', $data);
}
?>
<!doctype html><html lang="<?= $locale ?>" dir="<?= $locale === 'ar' ? 'rtl' : 'ltr' ?>">
<meta name="studio-context" content="patient-history-fixture">
<link rel="stylesheet" href="/assets/css/tailwind.css">
<link rel="stylesheet" href="/assets/css/studio-workspace.css">
<script defer src="/assets/js/studio-grid.js"></script>
<body class="studio" data-reads="<?= count($history::$calls) ?>"><?= $html, $reviewScripts ?></body></html>
<?php
if ($path !== '') {
    echo json_encode(['body'=>ob_get_clean(), 'session'=>$historySession->temp], JSON_THROW_ON_ERROR);
}
}
