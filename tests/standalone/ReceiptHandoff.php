<?php
// php -n tests/standalone/ReceiptHandoff.php. Capture SQL as text, never connect to a database.
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound(): self { return new self(); }
    }
}
namespace CodeIgniter\Database {
    final class BaseConnection {
        public array $queries = [], $batch = [], $scope = [];
        public function escape($value) { return "'" . $value . "'"; }
        public function escapeIdentifiers($value) { return $value; }
        public function prefixTable($value) { return 'fixture_' . $value; }
        public function tableExists($name) { return true; }
        public function fieldExists($name, $table) { return true; }
        public function query($sql) { $this->queries[] = $sql; return $this; }
        public function table($name) { $this->tableName = $name; return $this; }
        private string $tableName = '';
        public function select($columns) { return $this; }
        public function where($scope) { $this->scope = $scope; return $this; }
        public function get($limit) { return $this; }
        public function getRowArray() {
            return $this->tableName === 'finances' && $this->scope === ['clinic_id'=>4, 'id'=>'81',
                'patient_id'=>'5', 'transaction_type'=>'invoice'] ? ['id'=>81, 'clinic_id'=>4, 'patient_id'=>5, 'transaction_type'=>'invoice'] : null;
        }
        public function getResultArray() {
            return $this->tableName === 'settings' ? [['setting_value'=>'ILS']] : $this->batch;
        }
    }
}
namespace App\Services {
    // This synthetic invoice has no affected clinical sources.
    final class MoneyTrailService {
        public function affectedIds(int $clinic, array $ids): array {
            if ($clinic !== 4 || array_diff($ids, [81])) throw new \RuntimeException('Unexpected clinical review');
            return [];
        }
    }
}
namespace {
    use App\Libraries\FormRetry;
    use App\Libraries\StudioContext;
    use App\Services\FinanceStatementReadService;
    use App\Services\ReceiptDraft;
    use CodeIgniter\Exceptions\PageNotFoundException;

    if (PHP_SAPI !== 'cli') exit(2);
    foreach (['Libraries/FormRetry', 'Libraries/StudioContext', 'Libraries/PatientHistoryReturn', 'Services/SettingsService', 'Services/FinanceSettlementRequestService', 'Services/ReceiptDraft', 'Services/FinanceBookedCurrency',
        'Services/FinanceStatementReadService', 'Services/FinanceHistoryAudit', 'Services/ReceiptAllocation',
        'Services/InvoiceCorrectionReadService'] as $file) {
        require dirname(__DIR__, 2) . "/app/{$file}.php";
    }
    function site_url($path) { return '/' . $path; }
    function base_url($path = '') { return '/' . $path; }
    function csrf_hash() { return 'synthetic'; }
    function check($result, string $reason) {
        if (!$result) throw new RuntimeException($reason);
    }
    function denied(callable $read) {
        try { $read(); } catch (PageNotFoundException) { return; }
        throw new RuntimeException('Expected a concealed result.');
    }

    $db = new CodeIgniter\Database\BaseConnection();
    $read = new FinanceStatementReadService($db);
    $row = ['seq'=>101, 'id'=>'81', 'transaction_id'=>'INV-81', 'document_date'=>'2021-01-17', 'due'=>'9.08',
        'eligible'=>1, 'eligible_count'=>101, 'eligible_total'=>'1000000000000.08', 'has_uncertain'=>1, 'has_incompatible'=>1];
    $db->batch = [$row];
    $page = $read->openInvoices(4, 5, 'ILS', PHP_INT_MAX);
    check(count($db->queries) === 1, 'one page query');
    foreach (['f.clinic_id=4', 'f.patient_id=5', 'finance_id IN (SELECT id FROM fixture_finances WHERE clinic_id=4 AND patient_id=5',
        'COALESCE(moved.issue_day,f.transaction_date)', 'invoice_correction_issued', 'COUNT(DISTINCT kind)=3',
        'invoice_id IN (SELECT id FROM fixture_finances', 'payment_count<>all_payment_count', "COALESCE(payment_status,'')<>'cancelled'",
        'ORDER BY eligible DESC, document_date DESC, id DESC', 'SUM(IF(eligible,due,0)) OVER ()', 'ORDER BY seq LIMIT 100'] as $sql) {
        check(str_contains($db->queries[0], $sql), $sql);
    }
    check($page['page'] === 2 && $page['pages'] === 2 && $page['count'] === 101 && $page['total'] === '1000000000000.08'
        && $page['rows'] === [['id'=>81, 'number'=>'INV-81', 'date'=>'2021-01-17', 'due'=>'9.08']], 'exact totals and last page');
    $db->batch = [['seq'=>1, 'eligible'=>0, 'eligible_count'=>0, 'eligible_total'=>'0.00'] + $row];
    $review = $read->openInvoices(4, 5, 'ILS');
    check(!$review['rows'] && $review['uncertain'] && $review['incompatible'], 'no out-of-scope details on summary row');
    $db->batch = [];
    $empty = $read->openInvoices(4, 5, 'ILS');
    check(!$empty['rows'] && !$empty['uncertain'] && !$empty['incompatible'] && $empty['total'] === '0.00', 'verified zero');
    check($read->openInvoices(4, 5, 'UNKNOWN')['uncertain'] && count($db->queries) === 3, 'no fallback unit');
    $read->openInvoices(4, 5, 'ILS', oldestFirst: true);
    check(str_contains(end($db->queries), 'ORDER BY eligible DESC, document_date IS NULL, document_date ASC, id ASC'),
        'Allocation orders dated invoices before paging with deterministic ties');
    $session = new class {
        public array $data = ['active_clinic_id'=>4, 'user_id'=>7], $temp = [];
        public function get($key) { return $this->data[$key] ?? null; }
        public function getTempKeys() { return array_keys($this->temp); }
        public function getTempdata($key) { return $this->temp[$key] ?? null; }
        public function setTempdata($key, $data, $seconds) { $this->temp[$key] = $data; }
        public function removeTempdata($key) { unset($this->temp[$key]); }
    };
    $request = new class {
        public array $post = [];
        public function getPost($key) { return $this->post[$key] ?? null; }
    };
    $request->post = ['rendered_context'=>StudioContext::marker($session), 'invoice_id'=>'81', 'patient_id'=>'5',
        'transaction_type'=>'payment', 'amount_original'=>'٢٥٫٣٥', 'payment_method'=>'card', 'paid_date'=>'2026-12-11',
        'notes'=>'reference 123', 'currency'=>'USD', 'exchange_rate'=>'۳٫۷۷', 'base_currency'=>'ILS', 'return_to'=>'patient/5',
        'description'=>'standalone', 'service_type'=>'consultation', 'request_key'=>'never', 'settlement_revision'=>'never'];
    $service = new ReceiptDraft($db);
    $request->post['patient_id'] = '4';
    denied(fn() => $service->issue(4, $request, $session));
    $request->post['patient_id'] = '5';
    $request->post['rendered_context'] = 'stale';
    denied(fn() => $service->issue(4, $request, $session));
    $request->post['rendered_context'] = StudioContext::marker($session);
    $token = $service->issue(4, $request, $session)['token'];
    $invoice = ['clinic_id'=>4, 'transaction_type'=>'invoice', 'id'=>81, 'patient_id'=>5];
    denied(fn() => ReceiptDraft::take($session, ['id'=>82] + $invoice, $token));
    $session->data['active_clinic_id'] = 9;
    $expired = ['expired'=>true, 'back'=>'/finance/create?transaction_type=payment'];
    check(ReceiptDraft::take($session, ['clinic_id'=>9] + $invoice, $token) === $expired, 'other clinic gets no draft or patient');
    denied(fn() => ReceiptDraft::take($session, $invoice, $token));
    $session->data['active_clinic_id'] = 4;
    foreach (['user_id', 'active_clinic_membership_id', 'is_impersonating'] as $key) {
        $original = $session->data;
        $session->data[$key] = $key === 'is_impersonating' ? true : 12;
        check(ReceiptDraft::take($session, $invoice, $token) === $expired, 'no draft outside ' . $key);
        $session->data = $original;
    }
    $before = $session->temp;
    $receipt = ReceiptDraft::take($session, $invoice, $token);
    check(ReceiptDraft::take($session, $invoice, $token) === $receipt && $before === $session->temp,
        'reload and language switch keep one original expiry and return link');
    check($receipt['draft'] === ['amount_original'=>'25.35', 'currency'=>'USD', 'exchange_rate'=>'3.77',
        'payment_method'=>'card', 'paid_date'=>'2026-12-11', 'notes'=>'reference 123'], 'compatible fields only');
    check(preg_match('~^/finance/create\\?receipt_return=1&retry=([a-f0-9]{32})$~D', $receipt['back'], $match), 'opaque return');
    $back = FormRetry::take($session, 'finance/create', $match[1], false);
    check(ReceiptDraft::validReturn($db, 4, $back) && !ReceiptDraft::validReturn($db, 9, $back)
        && !ReceiptDraft::validReturn($db, 4, ['invoice_version'=>'changed'] + $back), 'return checks original invoice state');
    check($back['draft']['patient_id'] === '5' && $back['draft']['description'] === 'standalone'
        && $back['draft']['notes'] === 'reference 123' && $back['draft']['payment_method'] === 'card'
        && !isset($back['draft']['settlement_revision']) && $back['return_to'] === 'patient/5', 'standalone fields restored');
    check(ReceiptDraft::take($session, $invoice, $token) === $expired, 'return consumes original draft');
    $request->post['payment_method'] = '';
    $token = $service->issue(4, $request, $session)['token'];
    check(ReceiptDraft::take($session, $invoice, $token)['draft']['payment_method'] === '', 'no invented cash method');
    $session->temp[array_key_last($session->temp)]['until'] = time() - 1;
    check(ReceiptDraft::take($session, $invoice, $token) === $expired, 'expired handoff has clean return');
    foreach (['patient_id'=>9, 'amount_paid'=>'25.00', 'updated_at'=>'2026-12-22'] as $field=>$value) {
        $token = $service->issue(4, $request, $session)['token'];
        check(ReceiptDraft::take($session, [$field=>$value] + $invoice, $token) === $expired, 'changed ' . $field);
        check(ReceiptDraft::take($session, $invoice, $token) === $expired, 'stale fields cannot reappear');
        denied(fn() => FormRetry::take($session, 'finance/create', $token));
    }
    $ledger = 'patient/5?tab=finances&ledger_sort=2&ledger_dir=desc&history_ref=' . str_repeat('a', 32) . '&ledger_page=2';
    $request->post['return_to'] = $ledger;
    $issued = $service->issue(4, $request, $session);
    check(($issued['return_to'] ?? null) === $ledger, 'invoice returns to filtered page two for this patient');
    require dirname(__DIR__, 2) . '/app/Services/NavigationService.php';
    check((new App\Services\NavigationService())->previousSafe('finance', $issued['return_to']) === '/' . $ledger,
        'invoice Back keeps the opaque filtered patient destination');
    foreach (['patient/6?tab=finances', 'https://other.invalid/', '//other.invalid', 'finance', $ledger . '&q=private',
        'patient/5?tab=finances&history_ref=invalid'] as $invalid) {
        $request->post['return_to'] = $invalid;
        $issued = $service->issue(4, $request, $session);
        check(isset($issued['token']) && !array_key_exists('return_to', $issued), 'unapproved destination omitted');
    }
    echo "Receipt handoff projection and session checks passed (offline).\n";
}
