<?php
// php -n tests/standalone/FinanceCreationRetry.php — memory only, no application bootstrap.
declare(strict_types=1);

namespace App\Controllers { class BaseController {} trait ClinicalPrint {} }
namespace App\Models { class TenantAwareModel {} }

namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}

namespace {
    use App\Libraries\{FinanceCreateRetry, FormRetry, StudioContext};
    use App\Services\ProviderAllocationInput;

    if (PHP_SAPI !== 'cli') exit(2);
    foreach (['Controllers/Finance', 'Models/FinanceModel', 'Libraries/StudioContext', 'Libraries/FormRetry', 'Libraries/FinanceCreateRetry',
        'Services/ReceiptAllocation', 'Services/FinanceSettlementRequestService', 'Services/ProviderAllocationInput', 'Services/ClinicalChargeLineService', 'Services/ClinicSchedulingSettings'] as $file) {
        require dirname(__DIR__, 2) . '/app/' . $file . '.php';
    }
    function expect(bool $ok, string $case): void {
        if (!$ok) throw new RuntimeException($case);
    }
    function config(string $name): object { return (object) ['expiration'=>3600]; }
    function session(?string $name=null): mixed {
        return $name === null ? $GLOBALS['fixture'] : $GLOBALS['fixture']->get($name);
    }
    $fixture = new class {
        public array $values = ['active_clinic_id'=>12, 'user_id'=>7, 'active_clinic_membership_id'=>17,
            'is_impersonating'=>true, 'impersonated_clinic_id'=>12, 'impersonation_visit'=>['id'=>'one']];
        public array $post = [];
        private array $temporary = [];
        public function getPost(?string $key=null): mixed { return $key === null ? $this->post : ($this->post[$key] ?? null); }
        public function getGet(string $key): mixed { return null; }
        public function set(string $key, mixed $value): void { $this->values[$key] = $value; }
        public function get(string $key): mixed { return $this->values[$key] ?? null; }
        public function getTempKeys(): array { return array_keys($this->temporary); }
        public function setTempdata(string $key, array $value, int $ttl): void { $this->temporary[$key] = $value; }
        public function getTempdata(string $key): ?array { return $this->temporary[$key] ?? null; }
        public function removeTempdata(string $key): void { unset($this->temporary[$key]); }
    };
    $path = 'finance/23/corrections';
    $transfer = ['reason'=>'wrong file', 'destination_patient'=>9];
    $first = FormRetry::issue($fixture, $path, $transfer);
    $draft = FormRetry::take($fixture, $path, $first);
    foreach ([[$path, $first], ['finance/24/corrections', $draft['languageRetry']]] as [$route, $token]) {
        try {
            FormRetry::take($fixture, $route, $token);
            throw new RuntimeException('Replayed or cross-invoice transfer draft');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {}
    }
    $again = FormRetry::take($fixture, $path, $draft['languageRetry']);
    expect($again['until'] === $draft['until'] && array_intersect_key($again, $transfer) === $transfer,
        'Reload and language switch retain destination, reason and original expiry');
    FormRetry::discard($fixture, $path);
    function lang($key) { return $GLOBALS['financeLabels'][substr($key, 8)]; }
    $fixture->post = ['expense_category'=>'rent', 'amount_original'=>'25', 'discount_amount'=>'30',
        'tax_percentage'=>'5', 'service_details'=>'Studio rental'];
    $controller = new ReflectionClass(App\Controllers\Finance::class);
    $edit = $controller->newInstanceWithoutConstructor();
    $failure = $controller->getMethod('editFailureMessage');
    foreach (['en'=>'Discount amount cannot exceed amount.', 'ar'=>'لا يمكن أن يتجاوز الخصم المبلغ.'] as $locale=>$message) {
        $financeLabels = require dirname(__DIR__, 2) . "/app/Language/$locale/Finance.php";
        try {
            (new App\Models\FinanceModel())->computeGuardedTotals('25', '30', '5');
            throw new RuntimeException('Excess discount accepted');
        } catch (InvalidArgumentException $error) {
            expect($error->getMessage() === $message, 'localized discount error');
            expect($failure->invoke($edit, $error) === $message, 'localized expense edit rejection');
            foreach ([new InvalidArgumentException($message . ' private'), new RuntimeException($message)] as $unknown) {
                expect($failure->invoke($edit, $unknown) === lang('Finance.saveUnconfirmed'), 'hide unknown edit failures');
            }
            expect(FinanceCreateRetry::expense($fixture, null)['draft'] == $fixture->post, 'retain bill adjustments and service');
        }
    }
    $key = str_repeat('a', 32);
    $fixture->post = ['source_modal'=>'studio_finance_expense', 'quick_expense'=>'1', 'request_key'=>$key,
        'amount_original'=>'12.34', 'currency'=>'ILS', 'transaction_date'=>'2026-12-26', 'notes'=>'test'];
    $retry = FinanceCreateRetry::expense($fixture, null);
    expect($retry['path'] === 'finance' && $retry['draft'] == $fixture->post, 'keep the same paid expense identity');
    $fixture->post = ['employee_id'=>'87', 'employee_request_key'=>$key, 'expense_category'=>'salaries',
        'notes'=>'Pay & review', 'amount_original'=>'', 'description'=>['bad'], 'attachment'=>'file',
        'source_modal'=>'studio_finance_expense', 'rendered_context'=>'old', 'password'=>'private'];
    $expense = FinanceCreateRetry::expense($fixture, null);
    expect($expense['path'] === 'finance/expenses/create' && $expense['draft'] === [
        'amount_original'=>'', 'notes'=>'Pay & review', 'expense_category'=>'salaries',
        'employee_request_key'=>$key, 'employee_id'=>'87',
    ], 'Only the full salary form can restore the employee identity');
    $receipt = FinanceCreateRetry::expense($fixture, ['id'=>90]);
    expect($receipt['receipt'] === '90' && !isset($receipt['draft']['employee_request_key']), 'Receipt stays distinct');
    $fixture->post = ['source_modal'=>'patientChargeDrawer', 'transaction_type'=>'invoice', 'patient_id'=>'85',
        'discount_mode'=>'percent', 'discount_amount'=>'12.50', 'clinical_charge_line_ids'=>['2','4'], 'currency'=>'USD', 'exchange_rate'=>'3.40',
        'provider_split_enabled'=>'1', 'provider_type'=>['guest'], 'provider_name_snapshot'=>['Guest'],
        'provider_split_mode'=>['fixed'], 'provider_split_value'=>['5'], 'provider_mark_paid_now'=>['0'],
        'notes'=>'one', 'rendered_context'=>'old', 'check_scan'=>'file', 'is_admin'=>'ignored'];
    $invoice = FinanceCreateRetry::income($fixture, 12, 7);
    expect($invoice['path'] === 'patient/85/finance' && $invoice['draft']['clinical_charge_line_ids'] === ['2','4']
        && !array_intersect(['rendered_context','check_scan','is_admin'], array_keys($invoice['draft'])), 'Drawer fields');
    expect($invoice['draft']['discount_mode'] === 'percent' && $invoice['draft']['discount_amount'] === '12.50', 'Keep percentage on retry');
    $path = $invoice['path'];
    $one = FormRetry::issue($fixture, $path, $invoice);
    $fixture->post['notes'] = 'two';
    $two = FormRetry::issue($fixture, $path, FinanceCreateRetry::income($fixture, 12, 7));
    expect(FormRetry::take($fixture, $path, $two)['draft']['notes'] === 'two', 'Second tab');
    $first = FormRetry::take($fixture, $path, $one);
    $language = FormRetry::take($fixture, $path, $first['languageRetry']);
    expect($language['draft']['notes'] === 'one', 'First tab language change');
    $fields = ProviderAllocationInput::restoredCreateDraft(['restore'=>true, 'source'=>'patientChargeDrawer_reselect'], $language);
    $fixture->post['source_modal'] = 'patientChargeDrawer_reselect';
    $fixture->post['provider_recovery_pending'] = $fields['provider_recovery'];
    $fixture->post['provider_name_snapshot'] = ['Incomplete'];
    expect(FinanceCreateRetry::income($fixture, 12, 7)['draft']['provider_name_snapshot'] === ['Guest'], 'Interrupted rows');
    $original = $fixture->values;
    foreach (['active_clinic_id'=>2, 'user_id'=>3, 'active_clinic_membership_id'=>4, 'impersonation_visit'=>['id'=>'two']] as $name=>$value) {
        $fixture->values = [$name=>$value] + $original;
        expect(!ProviderAllocationInput::pendingDraft($fixture->post, 12, 7), 'Provider scope ' . $name);
        try {
            FormRetry::take($fixture, $path, $language['languageRetry']);
            throw new RuntimeException('Unexpected retry ' . $name);
        } catch (CodeIgniter\Exceptions\PageNotFoundException) {}
    }
    $fixture->values = $original;
    $fixture->post = ['transaction_type'=>'invoice', 'checkout_request_key'=>str_repeat('9', 48),
        'initial_payment_amount'=>'5.25', 'initial_receipt'=>'1', 'source_modal'=>'finance_create'];
    $income = FinanceCreateRetry::income($fixture, 12, 7);
    expect($income['draft']['checkout_request_key'] === $fixture->post['checkout_request_key']
        && $income['draft']['initial_payment_amount'] === '5.25', 'Checkout retry identity');
    unset($fixture->post['initial_receipt'], $fixture->post['initial_payment_amount'], $fixture->post['source_modal']);
    $fixture->post += ['patient_id'=>'85', 'clinical_charge_line_ids'=>['7'], 'line_prices'=>[7=>['original'=>'40.00','amount'=>'38.00']],
        'initial_credit'=>['total'=>'38.00', 'used'=>'38.00', 'unit'=>'ILS', 'confirm'=>'1', 'rows'=>[
            11=>['revision'=>str_repeat('a',64),'amount'=>'38.00'], 12=>['revision'=>str_repeat('b',64),'amount'=>'']]],
        '_check_scan_sha256'=>null, 'rendered_context'=>StudioContext::marker($fixture)];
    $draft = FinanceCreateRetry::income($fixture, 12, 7)['draft'];
    expect($draft['credit_amounts'] === $fixture->post['initial_credit']['rows'], 'Keep source revisions including blank receipts');
    foreach (['revision'=>'bad', 'amount'=>[], 'extra'=>'unexpected'] as $field=>$bad) {
        $originalRows = $fixture->post['initial_credit']['rows'];
        $fixture->post['initial_credit']['rows'][12][$field] = $bad;
        expect(!isset(FinanceCreateRetry::income($fixture, 12, 7)['draft']['credit_amounts']), 'Discard partial credit map');
        $fixture->post['initial_credit']['rows'] = $originalRows;
    }
    $payload = $fixture->post;
    unset($payload['checkout_request_key']);
    $exact = FinanceCreateRetry::creditRequest($payload, $fixture->post['checkout_request_key']);
    $token = FormRetry::issue($fixture, 'finance/create', $exact);
    $page = FormRetry::take($fixture, 'finance/create', $token);
    $resubmit = FormRetry::take($fixture, 'finance/create', $page['languageRetry'], false);
    expect($resubmit['creditRequest'] == $fixture->post && !isset($resubmit['draft']), 'Replay original terms without an editable invoice');
    try {
        FormRetry::take($fixture, 'finance/create', $page['languageRetry'], false);
        throw new RuntimeException('Reused credit retry');
    } catch (CodeIgniter\Exceptions\PageNotFoundException) {}
    $deadline = time() + 20;
    $next = FormRetry::issue($fixture, 'finance/create', $exact, $deadline);
    expect(FormRetry::take($fixture, 'finance/create', $next)['until'] === $deadline, 'Wrong scan cannot extend retry');
    FinanceCreateRetry::trackCredit($fixture, $token, time() - 1);
    expect(FinanceCreateRetry::expiredCredit($fixture, $token), 'Recognize scoped expiry');
    expect(!FinanceCreateRetry::expiredCredit($fixture, $next), 'Unknown token stays denied');
    FinanceCreateRetry::trackCredit($fixture, $next, time() + 20);
    FinanceCreateRetry::trackCredit($fixture, $next, null);
    expect(count($fixture->values['credit_retry_deadlines']) === 1 && FinanceCreateRetry::expiredCredit($fixture, $token),
        'Remove only the consumed deadline');
    $scan = new class {
        public int $error = UPLOAD_ERR_NO_FILE;
        public function getError(): int { return $this->error; }
        public function isValid(): bool { return $this->error === UPLOAD_ERR_OK; }
        public function getTempName(): string { return __FILE__; }
    };
    expect(FinanceCreateRetry::scanDigest($scan) === null && FinanceCreateRetry::scanDigest(null) === null, 'No scan');
    foreach ([UPLOAD_ERR_PARTIAL, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_CANT_WRITE] as $error) {
        $scan->error = $error;
        expect(FinanceCreateRetry::scanDigest($scan) === false, 'Failed upload cannot match absent scan');
    }
    $scan->error = UPLOAD_ERR_OK;
    expect(FinanceCreateRetry::scanDigest($scan) === hash_file('sha256', __FILE__), 'Exact scan digest');
    $fixture->values['active_clinic_id'] = 19;
    expect(!FinanceCreateRetry::expiredCredit($fixture, $token), 'Cross-clinic expiry stays denied');
    echo "Finance creation fields, draft separation, language and provider recovery passed.\n";
}
