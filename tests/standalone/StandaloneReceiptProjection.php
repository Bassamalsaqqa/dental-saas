<?php
// php -n tests/standalone/StandaloneReceiptProjection.php. In-memory fixtures only.
namespace CodeIgniter\Database {
    class BaseBuilder {}
    final class BaseConnection extends BaseBuilder
    {
        public int $transDepth = 1;
        public bool $review = false;
        public bool $documentLocked = false;
        public function fieldExists($field, $table) { return false; }
        public function getRowArray() {
            if ($this->table !== 'finances f') throw new \RuntimeException('Unexpected document');
            return ['entered_in_error'=>$this->review];
        }
        public bool $installed = false;
        public array $links = [];
        public array $payments = [];
        private string $table;
        public bool $locked = false;
        public function tableExists($table) { return $this->installed && in_array($table, ['finance_receipt_links', 'finance_payments'], true); }
        public function prefixTable($name) { return $name; }
        public function escapeIdentifiers($name) { return $name; }
        public function table($table) {
            if ($table !== 'finances f' && !$this->tableExists($table)) throw new \RuntimeException('Unexpected table');
            $this->table = $table;
            return $this;
        }
        public function where($key, $value = null) {
            if ($this->table === 'finances f' && (($key['f.clinic_id'] ?? null) !== 7 || !in_array($key['f.id'] ?? null, [3,8], true))) {
                throw new \RuntimeException('Wrong document scope');
            }
            if ($key === 'clinic_id' && $value !== 7) throw new \RuntimeException('Wrong clinic');
            return $this;
        }
        public function whereIn($key, $ids) {
            if ($key !== ($this->table === 'finance_payments' ? 'finance_id' : 'receipt_id') || $ids !== [3]) throw new \RuntimeException('Wrong receipt scope');
            return $this;
        }
        public function getCompiledSelect() { return 'fixture'; }
        public function query($sql) {
            $lock = str_ends_with($sql, ' FOR UPDATE');
            if ($this->table === 'finances f') $this->documentLocked = $lock;
            else $this->locked = $lock;
            return $this;
        }
        public function getResultArray() { return $this->table === 'finance_payments' ? $this->payments : $this->links; }
        public function __call($name, $args) { return $this; }
    }
}
namespace CodeIgniter\RESTful {
    class ResourceController { public $model; }
}
namespace App\Models {
    class FinancePaymentModel {
        public function builder() { return $this; }
        public function getTable() { return 'unrelated'; }
    }
    class ProviderPayoutModel extends FinancePaymentModel {}
    class ClinicalChargeLineModel extends FinancePaymentModel {}
    class FinanceLiquidityTransferModel extends FinancePaymentModel {}
    class FileAttachmentModel extends FinancePaymentModel {}
}
namespace {
    use App\Services\FinanceDocumentSummary;
    use App\Services\StandaloneReceiptProjection;

    if (PHP_SAPI !== 'cli') exit(2);
    function lang($key) { return $key; }
    function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
    $app = dirname(__DIR__, 2) . '/app/';
    foreach (['InvoiceCorrectionMoney','ReceiptAllocation','StandaloneReceiptProjection','FinanceBookedCurrency',
        'MoneyTrailService','ExaminationError','FinanceWebMoney','ProviderCurrencySummary','FinanceDocumentSummary','FinanceStatementReadService'] as $name) {
        require $app . "Services/$name.php";
    }
    require $app . 'Libraries/RecordRevision.php';
    require $app . 'Libraries/ApiEntityTag.php';
    require $app . 'Controllers/Api/Finance.php';

    $api = new App\Controllers\Api\Finance();
    $db = new CodeIgniter\Database\BaseConnection();
    $api->model = new class($db) {
        public function __construct(public $db) {}
        public function withInvoiceCorrectionBalances($rows, $clinic) { return $rows; }
    };
    $read = new ReflectionMethod($api, 'correctionBalances');
    $tag = new ReflectionMethod($api, 'financeTag');
    $receipt = ['id'=>3, 'clinic_id'=>7, 'patient_id'=>4, 'transaction_type'=>'payment', 'payment_status'=>'paid',
        'total_amount'=>'200.00', 'currency'=>'ILS', 'booked_currency'=>'ILS'];
    $invoice = ['id'=>8, 'transaction_type'=>'invoice', 'total_amount'=>'500.00', 'payment_status'=>'pending',
        'booked_currency'=>'ILS', 'clinic_id'=>7];
    $rows = [$receipt, $invoice, ['clinic_id'=>9] + $receipt];
    $project = fn() => $read->invoke($api, $rows, 7);
    check($project() === $rows, 'Optional schema absent');
    $old = $tag->invoke($api, $receipt, $receipt);
    $db->review = true;
    check($tag->invoke($api, $receipt, $receipt, true) !== $old && $db->documentLocked, 'Locked source review changes ETag');
    $db->review = false;
    $db->installed = true;
    check($project() === $rows && $tag->invoke($api, $receipt, $receipt) === $old, 'No historical credit or ETag churn');

    $leg = ['id'=>1, 'clinic_id'=>7, 'receipt_id'=>3, 'invoice_id'=>8, 'operation'=>'apply', 'amount_base'=>'120.01',
        'currency'=>'ILS', 'reason'=>'private'];
    $db->links = [$leg];
    [$applied, $unchanged, $foreign] = $project();
    $balance = $applied['standalone_receipt'];
    check($balance === ['currency'=>'ILS','original_base'=>'200.00','void_base'=>'0.00','refund_base'=>'0.00',
        'net_base'=>'200.00','allocated_base'=>'120.01','available_base'=>'79.99','refundable_base'=>'79.99'],
        'Exact partial allocation with two new public fields, no private fields');
    check($unchanged === $invoice && $foreign === $rows[2], 'Only current clinic receipt');
    foreach ([$receipt, $invoice] as $parent) {
        $before = $tag->invoke($api, $parent, $parent);
        $db->links[0]['id']++;
        check($tag->invoke($api, $parent, $parent, true) !== $before && $db->locked, 'Locked link identity');
    }
    $db->links[] = ['id'=>4,'operation'=>'move','amount_base'=>'-20.01'] + $leg;
    $db->links[] = ['id'=>5,'operation'=>'move','amount_base'=>'20.01','invoice_id'=>9] + $leg;
    check($project()[0]['standalone_receipt'] === $balance, 'Move conserved funds');
    $ledger = StandaloneReceiptProjection::position($receipt, $db->links, true);
    check($ledger['allocated_invoices'] === [8,9], 'Ledger uses both funded sources without exposing them in API');
    $db->links[] = ['id'=>6,'operation'=>'release','amount_base'=>'-20.01'] + $leg;
    check($project()[0]['standalone_receipt'] === ['currency'=>'ILS','original_base'=>'200.00','void_base'=>'0.00',
        'refund_base'=>'0.00','net_base'=>'200.00','allocated_base'=>'100.00','available_base'=>'100.00',
        'refundable_base'=>'100.00'], 'Release restored available and refundable without private fields');
    $db->links[] = ['id'=>7,'invoice_id'=>null,'operation'=>'refund','amount_base'=>'25.00',
        'business_date'=>'2026-12-21','void_payment_id'=>17] + $leg;
    check($project()[0]['standalone_receipt']['net_base'] === null, 'Missing child cannot establish a refund');
    $event = ['clinic_id'=>7, 'finance_id'=>3, 'currency'=>'ILS', 'exchange_rate'=>'1.000000', 'payment_date'=>'2026-12-21'];
    $db->payments = [['id'=>17, 'type'=>'refund', 'amount'=>'25.00', 'amount_original'=>'25.00'] + $event];
    check($project()[0]['standalone_receipt'] === ['currency'=>'ILS','original_base'=>'200.00','void_base'=>'0.00',
        'refund_base'=>'25.00','net_base'=>'175.00','allocated_base'=>'100.00','available_base'=>'75.00',
        'refundable_base'=>'75.00'], 'Refund reduced net, available and refundable without inflating allocated');
    $db->links[] = ['id'=>8,'amount_base'=>'75.00'] + $leg;
    $full = $project()[0];
    check($full['standalone_receipt'] === ['currency'=>'ILS','original_base'=>'200.00','void_base'=>'0.00',
        'refund_base'=>'25.00','net_base'=>'175.00','allocated_base'=>'175.00','available_base'=>'0.00',
        'refundable_base'=>'0.00'], 'Fully allocated after refund');
    $unknown = ['currency'=>null,'original_base'=>null,'void_base'=>null,'refund_base'=>null,
        'net_base'=>null,'allocated_base'=>null,'available_base'=>null,'refundable_base'=>null];
    foreach ([['currency'=>'USD'], ['amount_base'=>'200.01'], ['amount_base'=>'1.001'], ['operation'=>'release','amount_base'=>'1.00']] as $invalid) {
        check(StandaloneReceiptProjection::position($receipt, [$invalid + $leg]) === $unknown, 'Invalid history');
    }

    $db->links = [['invoice_id'=>null,'operation'=>'void','amount_base'=>'200.00',
        'business_date'=>'2026-12-21', 'void_payment_id'=>18] + $leg];
    $db->payments = [['id'=>18, 'type'=>'void', 'amount'=>'200.00', 'amount_original'=>'200.00'] + $event];
    $voided = $project()[0];
    check($voided['standalone_receipt'] === ['currency'=>'ILS','original_base'=>'200.00','void_base'=>'200.00',
        'refund_base'=>'0.00','net_base'=>'0.00','allocated_base'=>'0.00','available_base'=>'0.00',
        'refundable_base'=>'0.00'], 'Direct void');
    $void = ['finance_id'=>3, 'transaction_type'=>'payment', 'type'=>'void', 'amount'=>'200.00', 'booked_unit'=>'ILS'];
    $account = fn($source, $events, $due='500.00') => FinanceDocumentSummary::patientAccount(
        [$source, $invoice], $events, [8=>['id'=>8,'payment_count'=>0,'remaining'=>$due,
            'currency'=>'ILS','history_unknown'=>0]], 'ILS', '2026-12-22')['amounts'];
    $totals = $account($voided, [$void]);
    check($totals['Finance.moneyReceived'] === '200.00 ILS' && $totals['Finance.refundsAndVoids'] === '200.00 ILS'
        && $totals['Finance.netCashReceived'] === '0.00 ILS' && $totals['Finance.balanceDue'] === '500.00 ILS', 'Void counted once');
    $refundEvent = ['finance_id'=>3, 'transaction_type'=>'payment', 'type'=>'refund', 'amount'=>'25.00', 'booked_unit'=>'ILS'];
    $totals = $account($full, [$refundEvent], '325.00');
    check($totals['Finance.moneyReceived'] === '200.00 ILS' && $totals['Finance.refundsAndVoids'] === '25.00 ILS'
        && $totals['Finance.netCashReceived'] === '175.00 ILS' && $totals['Finance.balanceDue'] === '325.00 ILS',
        'Refund counted once with no duplicate cash');
    $db->links = [$leg, ['id'=>9,'amount_base'=>'79.99'] + $leg];
    $db->payments = [];
    $fullNoRefund = $project()[0];
    $totals = $account($fullNoRefund, [], '300.00');
    check($totals['Finance.netCashReceived'] === '200.00 ILS' && $totals['Finance.balanceDue'] === '300.00 ILS', 'No duplicate cash');
    foreach ([[], [$void,$void], [['booked_unit'=>'USD'] + $void], [['amount'=>'199.99'] + $void]] as $events) {
        check($account($voided, $events)['Finance.netCashReceived'] === 'Finance.historicalBalanceUnavailable', 'Incomplete history');
    }
    echo "Standalone receipt balances, API validators and patient totals passed\n";
}
