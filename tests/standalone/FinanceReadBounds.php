<?php
// Real report controller and action decisions, with synthetic counts and projected rows.
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound($message) { return new self($message); }
    }
}
namespace CodeIgniter\Database {
    class BaseConnection {
        public array $batches = [];
        public function escape($value) { return "'$value'"; }
        public function query($sql) { return $this; }
        public function getResultArray() {
            $open = ['currency'=>'ILS', 'remaining'=>10, 'payment_count'=>0, 'all_payment_count'=>0];
            return [['id'=>3, 'history_unknown'=>0] + $open, ['id'=>4, 'history_unknown'=>1] + $open];
        }
    }
}
namespace App\Libraries {
    class ApiRuntimeContext { public static function getUserId() { return 7; } }
}
namespace App\Services {
    class InvoiceCorrectionReadService {
        public function __construct(private $db) {}
        public function datedReceivableProjection($clinic, $date, $ids) {
            $this->db->batches[] = $ids;
            return 'synthetic';
        }
    }
    class FinanceAnalysis {
        public function read() {
            return ['ledger'=>['rows'=>[], 'treasury_rows'=>[], 'summary'=>['undated_expense_accounts'=>[]],
                'reporting_currency'=>'ILS'], 'stats'=>[], 'treasury_closing'=>[], 'owner_summary'=>[],
                'receivable'=>['invoice_count'=>$GLOBALS['ar']], 'payable'=>['expense_count'=>$GLOBALS['ap']]];
        }
    }
}
namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController {
        protected $request, $permissionService;
        protected function normalizeDateOnly($date) { return null; }
        protected function initPermissionService() { $this->permissionService = $this; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    foreach (['FinanceWebMoney','FinanceCashReadService','ProviderCurrencySummary','FinanceDocumentSummary',
        'FinanceStatementReadService','FinanceObligationReadService','../Controllers/Finance'] as $file) {
        require __DIR__ . '/../../app/Services/' . $file . '.php';
    }
    function check($ok, $label) { if (!$ok) throw new RuntimeException($label); }
    function session() { return $GLOBALS['report']; }
    function settings() { return $GLOBALS['report']; }
    function lang($key) { return $key; }
    $report = new class extends App\Controllers\Finance {
        public array $calls = [];
        public function __construct() {
            $this->planGuard = new class {
                public array $grants = ['finance'=>true, 'export'=>false];
                public function reportGrants() { return $this->grants; }
            };
            $this->request = $this->financeModel = $this->financeTreasuryService = $this;
        }
        public function denyReports() { $this->planGuard->grants = ['finance'=>false, 'export'=>true]; }
        public function get($key, $default = null) { return $key === 'active_clinic_id' ? 8 : $default; }
        public function getGet($key) { return in_array($key, ['ar_page','ap_page']) ? 2 : null; }
        public function getLocale() { return 'en'; }
        public function getCurrencySymbol() { return 'ILS'; }
        public function maySeeTeamEarnings() { return true; }
        public function summarizeMovement() { return []; }
        public function view($name, $data) { return $data; }
        public function getAccountsReceivableAgingDetailByClinic($clinic,$date,$limit,$offset) {
            $this->calls[] = 'ar';
            return [$clinic,$limit,$offset];
        }
        public function getAccountsPayableAgingDetailByClinic($clinic,$date,$limit,$offset) {
            $this->calls[] = 'ap';
            return [$clinic,$limit,$offset];
        }
    };
    foreach ([[100,101,['ap']], [101,100,['ar']], [0,0,[]], [null,null,['ar','ap']]] as [$ar,$ap,$expected]) {
        $report->calls = [];
        $data = $report->reports();
        check($data['can_export_finance'] === false, 'view without export');
        check($report->calls === $expected, 'page two query bounds');
        foreach (['ar','ap'] as $side) {
            check($data[$side.'_aging_detail'] === (in_array($side,$expected) ? [8,100,100] : []), $side);
        }
    }

    $report->denyReports();
    $report->calls = [];
    try {
        $report->reports();
        throw new RuntimeException('export alone granted report access');
    } catch (CodeIgniter\Exceptions\PageNotFoundException $denied) {
        check($report->calls === [], 'denied before detail queries');
    }

    $db = new CodeIgniter\Database\BaseConnection();
    $service = new App\Services\FinanceObligationReadService($db);
    $invoice = ['transaction_type'=>'invoice','total_amount'=>10,'amount'=>10];
    $blocked = [['id'=>1,'payment_status'=>'cancelled'] + $invoice,
        ['id'=>2,'payment_status'=>'pending','total_amount'=>0,'balance_due'=>10] + $invoice];
    $actions = fn($rows) => $service->invoiceActions(8, $rows, 'ILS', '2026-01-01');
    check($actions($blocked) === [1=>false,2=>false] && !$db->batches, 'all blocked');
    $mixed = array_merge([['id'=>1] + $invoice], $blocked, [
        ['id'=>0] + $invoice, ['id'=>6,'transaction_type'=>'expense'],
        ['id'=>3,'payment_status'=>'cancelled'] + $invoice, ['id'=>3,'payment_status'=>'paid'] + $invoice,
        ['id'=>4] + $invoice, ['id'=>5] + $invoice,
    ]);
    check($actions($mixed) === [1=>false,2=>false,3=>true,4=>false,5=>false], 'last duplicate, paid open, unknown and missing history');
    check($db->batches === [[3,4,5]], 'project only candidates');
    echo "Finance read bounds passed\n";
}
