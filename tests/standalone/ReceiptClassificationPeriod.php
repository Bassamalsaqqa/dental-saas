<?php
// Exercise receipt inspection and the locked period rule using only in-memory evidence.
namespace CodeIgniter\Database {
    class BaseBuilder {}
    final class BaseConnection extends BaseBuilder {
        public int $transDepth = 1;
        public ?string $through = null;
        public array $queries = [];
        private string $table;
        public function tableExists($table) { return $table === 'finance_periods'; }
        public function table($table) { $this->table = $table; return $this; }
        public function select($fields) { return $this; }
        public function where($key, $value = null) {
            if ($key === 'clinic_id' && $value !== 7) throw new \RuntimeException('Wrong clinic');
            return $this;
        }
        public function whereIn($key, $values) {
            if ($this->table !== 'finances' || $key !== 'patient_id' || $values !== [1]) throw new \RuntimeException('Wrong refund scope');
            return $this;
        }
        public function groupStart() { return $this; }
        public function orWhere($key, $value) { return $this; }
        public function groupEnd() { return $this; }
        public function orderBy(...$args) { return $this; }
        public function limit($n) { return $this; }
        public function getCompiledSelect() { return $this->table; }
        public function get() { return $this; }
        public function query($sql) { $this->queries[] = $sql; return $this; }
        public function getRowArray() { return null; }
        public function getResultArray() {
            return $this->table === 'finance_periods' && $this->through ? [['through_day'=>$this->through]] : [];
        }
    }
}
namespace App\Services {
    final class FinanceBookedCurrency {
        public function compatibleActions(...$args) { return [42=>true]; }
    }
}
namespace {
    use App\Services\{ReceiptAllocation, FinancePeriod};
    if (PHP_SAPI !== 'cli') exit(2);
    foreach (['ReceiptAllocation','ClinicSchedulingSettings','FinancePeriod','InvoiceCorrectionMoney','FinanceTreasuryService'] as $name) {
        require __DIR__ . "/../../app/Services/$name.php";
    }
    function config($name) { return (object)['receiptLinksEnabled'=>true]; }
    function lang($key) { return $key; }
    function check($ok, $reason) { if (!$ok) throw new RuntimeException($reason); }
    $db = new CodeIgniter\Database\BaseConnection();
    $service = new ReceiptAllocation($db);
    $receipt = ['id'=>42,'clinic_id'=>7,'patient_id'=>1,'transaction_type'=>'payment','payment_status'=>'paid',
        'currency'=>'ILS','exchange_rate'=>'1','paid_date'=>'2026-12-20','transaction_date'=>'2026-12-19',
        'payment_method'=>'cash','liquidity_account'=>'safe_cash','amount'=>'100.00','amount_original'=>'100.00',
        'total_amount'=>'100.00','amount_paid'=>'100.00','balance_due'=>'0.00'];
    foreach ([null,'2026-12-19','2026-12-20','2026-12-21',null] as $through) {
        $db->through = $through;
        $closed = $through !== null && $through >= $receipt['paid_date'];
        $info = $service->inspect(7, $receipt, '2026-12-27', [], []);
        check($info['can_classify'] === !$closed && $info['classification_closed'] === $closed, 'classification availability');
        check(end($db->queries) === 'finance_periods', 'unlocked inspection');
        $operations ??= $info['operations'];
        check($operations && $operations === $info['operations'], 'preserve unrelated operations');
        try {
            FinancePeriod::requireOpen($db, 7, $receipt['paid_date']);
            check(!$closed, 'closed period accepted');
        } catch (DomainException $e) {
            check($closed && $e->getMessage() === 'Finance.periodClosed', 'wrong denial');
        }
        check(end($db->queries) === 'finance_periods FOR UPDATE', 'missing write lock');
    }
    echo "Receipt classification period checks passed\n";
}
