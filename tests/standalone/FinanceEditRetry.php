<?php
// php -n tests/standalone/FinanceEditRetry.php — synthetic session and PHP views only.
declare(strict_types=1);

namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}

namespace {
    use App\Libraries\{FinanceEditRetry, FormRetry};
    use App\Services\{FinanceMutationService, FinanceSettlementRequestService};
    use CodeIgniter\Exceptions\PageNotFoundException;

    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    foreach (['Libraries/StudioContext', 'Libraries/FormRetry', 'Libraries/FinanceEditRetry',
        'Services/ReceiptAllocation', 'Services/ProviderCurrencySummary', 'Services/FinanceWriteTransaction', 'Services/FinanceMutationService', 'Services/FinanceSettlementRequestService', 'Services/FinanceWebMoney'] as $file) {
        require APPPATH . $file . '.php';
    }
    set_error_handler(static fn($level, $message) => throw new ErrorException($message));
    function check(bool $ok, string $case): void {
        if (!$ok) throw new RuntimeException($case);
    }
    function helper() {}
    function csrf_field() { return ''; }
    function asset_version() { return 'fixture'; }
    function base_url($path) { return '/' . $path; }
    function workflow_cancel($path, $return) { return base_url($return ?? $path); }
    function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function old() { throw new RuntimeException('Unexpected global old input'); }
    function has_permission($module, $action) { return $module === $GLOBALS['viewModule'] && $action === 'view'; }
    function lang($key) {
        $text = $GLOBALS['labels'];
        foreach (explode('.', $key) as $part) $text = $text[$part] ?? $key;
        return $text;
    }
    function session($key) { return $GLOBALS['fixture']->get($key); }
    function service($name) {
        check($name === 'request', 'Unexpected service');
        return $GLOBALS['fixture'];
    }
    function view($name, $data = []) {
        return (new class($data) {
            function __construct(private array $data) {}
            function getData() { return $this->data; }
            function extend() {}
            function section() {}
            function endSection() {}
            function render($name) {
                extract($this->data);
                ob_start();
                try { include APPPATH . "Views/$name.php"; return ob_get_contents(); }
                finally { ob_end_clean(); }
            }
        })->render($name);
    }
    $fixture = new class {
        public array $state = ['active_clinic_id'=>12, 'user_id'=>7, 'active_clinic_membership_id'=>17,
            'error'=>'Other error', 'errors'=>['notes'=>'Other problem']];
        public array $post = [];
        private array $temp = [];
        function get($key) { return $this->state[$key] ?? null; }
        function getPost($key=null) { return $key === null ? $this->post : ($this->post[$key] ?? null); }
        function getGet() { return null; }
        function getFile() { return $this; }
        function getError() { return UPLOAD_ERR_OK; }
        function getUri() { return $this; }
        function getPath() { return 'finance/41/edit'; }
        function getTempKeys() { return array_keys($this->temp); }
        function setTempdata($key, $value, $ttl) { $this->temp[$key] = $value; }
        function getTempdata($key) { return $this->temp[$key] ?? null; }
        function removeTempdata($key) { unset($this->temp[$key]); }
    };
    $path = 'finance/41/edit';
    $invoice = ['clinic_id'=>12, 'id'=>41, 'transaction_id'=>'INV41', 'transaction_type'=>'invoice',
        'patient_id'=>9, 'amount_original'=>'25.00', 'currency'=>'USD', 'exchange_rate'=>'3.451234',
        'amount'=>'86.28', 'total_amount'=>'86.28', 'description'=>'Original document'];
    $direct = ['transaction_id'=>'PAY41', 'transaction_type'=>'payment'] + $invoice;
    $return = 'patient/9?tab=finances';
    $fixture->post = ['internal_note'=>'First <note>', 'notes'=>'Private draft', 'csrf'=>'secret',
        'description'=>'Forged text', 'rendered_context'=>'old', 'transaction_type'=>'refund',
        'request_key'=>'wrong', 'amount_original'=>'', 'check_scan'=>'file', 'exchange_rate'=>'',
        'provider_type'=>[3=>'guest'], 'provider_name_snapshot'=>[3=>'Guest'], 'provider_split_enabled'=>'1',
        'provider_split_mode'=>[3=>'fixed'], 'provider_split_value'=>[3=>'12'],
        'provider_split_version'=>FinanceMutationService::allocationVersion([])];
    $reject = fn() => FinanceEditRetry::rejected($fixture, $invoice, 'Finance.invoiceChangeRejected') + ['return_to'=>$return];
    $one = FormRetry::issue($fixture, $path, $reject());
    $fixture->post['internal_note'] = 'Second note';
    $two = FormRetry::issue($fixture, $path, $reject());
    $read = fn($token, $row) => FormRetry::take($fixture, $path, $token, review:
        fn($retry) => FinanceEditRetry::review($retry, $row));
    $deny = function ($target, $token) use ($fixture) {
        try {
            FormRetry::take($fixture, $target, $token);
            throw new RuntimeException('Accepted a different context or consumed token');
        } catch (PageNotFoundException) {}
    };
    $deny('finance/42/edit', $one);
    $fixture->state['active_clinic_membership_id']++;
    $deny($path, $one);
    $fixture->state['active_clinic_membership_id']--;
    check($read($two, $invoice)['draft'] === ['internal_note'=>'Second note'], 'Separate tab');
    $first = $read($one, $invoice);
    $deny($path, $one);
    check($first['draft'] === ['internal_note'=>'First <note>'], 'Only the note may return');
    $payment = FinanceEditRetry::rejected($fixture, $direct, null, ['service_type'=>'Finance.creationFields.service_type']);
    check($payment['draft'] === ['description'=>'Forged text', 'notes'=>'Private draft'] && !isset($payment['reattach']),
        'Only descriptive fields may return');
    $old = $payment;
    $old['draft'] += ['amount_original'=>'999', 'provider_name_snapshot'=>[3=>'Guest']];
    check(FinanceEditRetry::review($old, $direct)['draft'] === $payment['draft'], 'Strip obsolete financial drafts');
    check(!isset(FinanceEditRetry::review($payment, ['patient_id'=>8] + $direct)['draft']), 'Changed patient');
    $viewModule = 'finance';
    foreach (['en','ar'] as $locale) {
        foreach (['Finance','Studio','ActivityLog'] as $group) $labels[$group] = require APPPATH . "Language/$locale/$group.php";
        $render = function ($finance, $retry) use ($return) {
            if (isset($retry['message'])) $retry['error'] = lang($retry['message']);
            return view('finance/edit', ['finance'=>$finance, 'directRetry'=>$retry, 'directDraft'=>$retry['draft'] ?? [],
                'payment_edit_lock'=>'posted', 'provider_payouts'=>[], 'base_currency'=>'ILS', 'currency_options'=>['ILS','USD'], 'return_to'=>$return,
                'patients'=>[['id'=>9, 'first_name'=>'Selected', 'last_name'=>'Patient']]]);
        };
        if ($locale === 'ar') $first = $read($first['languageRetry'], $invoice);
        $html = $render($invoice, $first);
        check(str_contains($html, 'First &lt;note&gt;</textarea>') && str_contains($html, 'Original document')
            && str_contains($html, 'data-prevent-repeat')
            && str_contains($html, 'data-recovered') && str_contains($html, 'href="/'.$return.'"')
            && str_contains($html, esc(lang('Finance.invoiceChangeRejected'))) && str_contains($html, 'href="#invoiceInternalNote"')
            && !str_contains($html, 'Forged text') && !str_contains($html, 'Other error'), 'Invoice recovery ' . $locale);
        $html = $render($direct, FinanceEditRetry::review($payment, $direct));
        check(str_contains($html, 'Private draft') && str_contains($html, 'href="#entry-service"')
            && str_contains($html, esc(lang('Finance.creationFields.service_type')))
            && str_contains($html, FinanceSettlementRequestService::parentVersion($direct))
            && !str_contains($html, 'id="exchangeRate"') && !str_contains($html, 'Other problem'), 'Direct edit ' . $locale);
        foreach ([$invoice, $direct] as $row) {
            $unknown = FinanceEditRetry::rejected($fixture, $row, 'Finance.saveUnconfirmed');
            check(!isset($unknown['draft']), 'No recovery after unknown result');
            foreach (['finance', 'activity_log'] as $viewModule) {
                $isNote = $row === $invoice;
                $canView = $viewModule === ($isNote ? 'activity_log' : 'finance');
                $link = $isNote ? '/activity-log?entity_type=finance&amp;action=update' : '/finance/41';
                $html = $render($row, $unknown);
                check(!str_contains($html, '<form') && !str_contains($html, 'data-recovered')
                    && str_contains($html, esc(lang($canView ? 'Finance.saveUnconfirmed' : 'Finance.editAskManager')))
                    && str_contains($html, 'href="'.$link.'"') === $canView, 'Review without repost');
            }
        }
    }
    $stale = $read($first['languageRetry'], ['transaction_id'=>'REPLACED'] + $invoice);
    $again = $read($stale['languageRetry'], $invoice);
    check($again['message'] === 'Studio.recordNeedsReview' && !isset($again['draft']), 'Stale language handoff');
    echo "Finance edit recovery passed for direct transactions and invoice notes in EN and AR.\n";
}
