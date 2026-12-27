<?php
declare(strict_types=1);

// Render the actual template with synthetic records, without CI, storage or feature activation.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($GLOBALS['locale'] . ' ' . $message);
}
require_once APPPATH . 'Services/FinanceWebMoney.php';
require_once APPPATH . 'Services/InvoiceLinePrices.php';
function old($name, $default) { return $default; }
function helper($name) {}
function asset_version($path) { return 'fixture'; }
function base_url($path) { return '/' . $path; }
function site_url($path) { return '/' . $path; }
function view($name, $data = []) {
    if ($name === 'finance/partials/destination_patient') {
        extract($data);
        ob_start();
        require APPPATH.'Views/finance/partials/destination_patient.php';
        return ob_get_clean();
    }
    if ($name !== 'components/studio_context') throw new RuntimeException($name);
    return '<input type="hidden" name="rendered_context" value="fixture">';
}
function csrf_field() { return '<input type="hidden" name="csrf" value="fixture">'; }
function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function lang($key)
{
    [$group, $name] = explode('.', $key, 2);
    if (in_array($group, ['Finance','Studio','UI'], true)) {
        check(isset($GLOBALS['pickerLabels'][$group][$name]), "Missing $key");
        return $GLOBALS['pickerLabels'][$group][$name];
    }
    check($group === 'InvoiceCorrections' && isset($GLOBALS['labels'][$name]), "Missing $key");
    return $GLOBALS['labels'][$name];
}
function session()
{
    return new class {
        public function getFlashdata($key) { return $GLOBALS['flash'][$key] ?? null; }
    };
}
function service($name)
{
    check($name === 'request', 'Unexpected service');
    return new class {
        public function getLocale() { return $GLOBALS['locale']; }
    };
}

final class CorrectionDocumentView
{
    public function extend($layout) { check($layout === 'layouts/studio', 'Expected Studio layout'); }
    public function section($name) {}
    public function endSection() {}
    public function compose(bool $canWrite, int $price = 10000, mixed $requestedCharge = null, bool $canPrice = true, ?string $transferAmount = null, ?array $transferDraft = null, ?array $transferDestination = null, bool $mayChangePrice = true): string
    {
        $invoice = ['id'=>23, 'patient_id'=>1, 'currency'=>'ILS', 'exchange_rate'=>1, 'payment_status'=>'paid'];
        $bookedUnit = 'ILS';
        if ($requestedCharge !== null) $sourceReview = ['direct'=>false, 'charges'=>[73]];
        if ($requestedCharge !== null) $priceLines = ['73:15.00'=>['name'=>'A','price'=>'15.00'], '74:85.00'=>['name'=>'B','price'=>'85.00']];
        $position = ['remaining_base'=>'0.00', 'effective_settlement'=>'100.00', 'corrected_charge_cents'=>$price, 'corrected_charge'=>number_format($price/100,2)];
        $corrections = [];
        $idempotencyKey = 'correction-fixture-key';
        ob_start();
        require APPPATH . 'Views/finance/corrections/index.php';
        return ob_get_clean();
    }
    public function transferPreview(string $reason): string
    {
        $preview = ['invoice'=>['id'=>23, 'currency'=>'ILS'], 'transfer'=>['from'=>'A', 'to'=>'B'],
            'projected_position'=>['patient_credit_cents'=>0], 'source_hash'=>'reviewed'];
        $payload = ['reason'=>$reason, 'amount_original'=>'100.00', 'destination_patient'=>'2', 'idempotency_key'=>'same-key'];
        ob_start();
        require APPPATH . 'Views/finance/corrections/preview.php';
        return ob_get_clean();
    }
    public function render(array $document, bool $canWrite, ?array $retry = null): string
    {
        $languageRetry = $retry['languageRetry'] ?? null;
        $canApply = true;
        $references = [101=>'INV-101',103=>'INV-103'];
        $creditLimit = '50.00 ILS';
        $linkedTargets = [['id'=>104, 'transaction_id'=>'INV-104', 'transaction_date'=>'2026-12-27', 'due_label'=>'50.00 ILS']];
        $idempotencyKey = 'allocation-fixture-key';
        ob_start();
        require APPPATH . 'Views/finance/corrections/document.php';
        return ob_get_clean();
    }
}

$view = new CorrectionDocumentView();
$correction = ['id'=>17, 'document_mode'=>'operational', 'finance_id'=>23, 'document_number'=>'DOC-17', 'amount_original'=>'123.40',
    'currency'=>'ILS', 'issued_at'=>'2026-12-01 10:01:00', 'created_by'=>8, 'reason'=>"سبب\n<test> & text"];
$application = ['amount_original'=>'20.50', 'currency'=>'ILS', 'created_at'=>'2026-12-02 11:22:00', 'return_history'=>[]];
$history = [['created_at'=>'2026-12-03 12:34:00', 'reason'=>'<returned> & إرجاع']];
$rows = [
    ['id'=>31, 'target_finance_id'=>101] + $application,
    ['id'=>32, 'target_finance_id'=>102, 'return_history'=>$history] + $application,
    ['id'=>33, 'target_finance_id'=>103] + $application,
];

foreach (['en'=>'ltr', 'ar'=>'rtl'] as $locale => $dir) {
    $labels = require APPPATH . "Language/$locale/InvoiceCorrections.php";
    foreach (['Finance','Studio','UI'] as $group) $pickerLabels[$group] = require APPPATH."Language/$locale/$group.php";
    $financeLabels = $pickerLabels['Finance'];
    $sources = [['id'=>73,'entered_in_error'=>1], ['id'=>74,'procedure_name'=>'Other']];
    $prices = ['73:15.00'=>['name'=>'Private'], '74:85.00'=>['name'=>'Other']];
    $display = \App\Services\InvoiceLinePrices::forDisplay($prices, $sources);
    check($display['73:15.00']['name'] === $financeLabels['affectedCharge'].' #73'
        && $display['74:85.00']['name'] === 'Other', 'Only affected charge is concealed');
    $snapshot = ['id'=>73, 'name'=>'Private', 'before'=>'15.00', 'after'=>'0.00'];
    [$safe] = \App\Services\InvoiceLinePrices::forDisplay([$snapshot], $sources);
    check($safe['name'] === $display['73:15.00']['name'] && $snapshot['name'] === 'Private', 'Preserve snapshot');
    $flash = ['correction_success'=>'<issued>'];
    $document = compact('correction') + ['applications'=>$rows, 'source_hash'=>'source-fixture'];
    $html = $view->render($document, true);
    check(!str_contains($view->compose(true, mayChangePrice:false), 'id="ic-amount"'), 'No out-of-scope price form');
    $recover = $view->render($document, true, ['languageRetry'=>'rotated', 'draft'=>['amount_original'=>'١٢٫٥٠','target_finance_id'=>'104']]);
    check(str_contains($recover, 'data-transfer-retry="rotated"') && str_contains($recover, 'studio-corrections.js')
        && str_contains($recover, 'value="١٢٫٥٠"') && str_contains($recover, 'value="104" selected')
        && !str_contains($recover, ' checked'), 'Restore allowed allocation without confirming');
    $recover = $view->render($document, true, ['application'=>31,'draft'=>['reason'=>'<review>']]);
    check(substr_count($recover, '&lt;review&gt;') === 1 && substr_count($recover, 'class="ic-noprint" open') === 1
        && !str_contains($recover, ' checked'), 'Only the attempted return reopens with its escaped reason');
    check(substr_count($html, 'data-reason-choices=') === 2, 'Only pending applications offer return reasons');
    check(substr_count($html, esc($labels['returnReasonRequired'])) === 2, 'Return-specific validation');
    check(str_contains($view->compose(true, 10000, '73:15.00'), 'value="73:15.00" selected'), 'Select affected charge');
    check(str_contains($view->compose(true, 10000, '73:10.00'), 'value="" selected disabled'), 'Stale charge requires review');
    check(!str_contains($view->compose(false, 10000, '73:15.00'), 'id="ic-line"'), 'Viewer has no charge selector');
    foreach (['74:85.00', 'invoice', ['73:15.00']] as $bad) {
        $stale = $view->compose(true, 10000, $bad);
        check(str_contains($stale, 'value="" selected disabled') && !str_contains($stale, 'value="74:85.00" selected'), 'No fallback selection');
    }
    $unavailable = $view->compose(true, 10000, '73:15.00', false);
    check(!str_contains($unavailable, 'name="amount_original"') && str_contains($unavailable, esc($labels['reviewTarget'])), 'No fallback amount form');
    check(str_contains($unavailable, 'href="/finance/23/corrections">'.esc($labels['reviewInvoice']).'</a>')
        && !str_contains($unavailable, 'name="price_line"'), 'Explicit invoice review without a replacement target');
    $move = $view->compose(true, transferAmount:'100.00');
    check(str_contains($move, 'id="ic-transfer-reason" name="reason" dir="auto" required maxlength="2000"')
        && str_contains($move, esc(json_encode([$labels['wrongPatient']])))
        && str_contains($move, '>'.esc($labels['wrongPatient']).'</textarea>'), 'Editable transfer suggestion');
    $reason = $labels['wrongPatient'].' <extra> & note';
    $draft = $view->compose(true, transferAmount:'100.00', transferDraft:['reason'=>$reason],
        transferDestination:['id'=>2,'first_name'=>'Demo','last_name'=>'Patient','patient_id'=>'P2']);
    check(str_contains($draft, '<option selected value="2">Demo Patient · P2</option>') && !str_contains($move, '<option selected'),
        'Only the revalidated destination is selected');
    check(str_contains($draft, '<details class="ic-card" open>') && substr_count($draft, esc($reason)) === 1,
        'Keep transfer draft out of price corrections');
    $preview = $view->transferPreview($reason);
    check(str_contains($preview, 'data-correction-return="/finance/23/corrections"'), 'Safe GET after cached review');
    foreach ([$view->compose(true), $view->compose(true, canPrice:false), $move, $preview] as $page) {
        check(substr_count($page, '<form ') === ($page === $move ? 2 : 1)
            && substr_count($page, 'autocomplete="off"') === substr_count($page, '<form '),
            'Disable native history completion on every correction form');
    }
    check(str_contains($preview, '<bdi>'.esc($reason).'</bdi>') && str_contains($preview, 'name="reason" value="'.esc($reason).'"')
        && str_contains($preview, 'name="idempotency_key" value="same-key"'), 'Reviewed reason survives issue form');
    $compose = $view->compose(true);
    foreach (['name="new_total"', 'name="rendered_context"', 'name="reviewed_total" value="100.00"', esc($labels['editPrice'])] as $control) {
        check(str_contains($compose, $control), "Missing $control");
    }
    $zero = $view->compose(true, 0);
    check(str_contains($zero, 'name="new_total"') && str_contains($zero, 'name="reviewed_total" value="0.00"')
        && !str_contains($zero, 'name="amount_original"'), 'A fully credited invoice permits a reviewed new price only');
    check(str_contains($compose, esc(json_encode([$labels['priceError'], $labels['serviceCancelled']])))
        && str_contains($compose, esc($labels['reasonRequired'])), 'Correction suggestions and validation');
    check(!str_contains($view->compose(false), 'data-reason-choices='), 'No correction controls for viewer');
    foreach (['studio-corrections.css?v=fixture', 'dir="' . $dir . '"', 'href="/finance/23/corrections"',
        'href="/finance/23"', 'role="status">&lt;issued&gt;', 'DOC-17', '123.40', '20.50 ILS',
        esc($correction['reason']), $history[0]['created_at'], esc($history[0]['reason'])] as $part) {
        check(str_contains($html, $part), "Missing $part");
    }
    foreach (['document','operationalNotice','preservation','noEdit','audit','returned','printHelp',
        'separateRefund','returnConfirm','returnApplication','allocateConfirm','allocateAction','allocationHelp'] as $key) {
        check(str_contains($html, esc($labels[$key])), "Missing $key");
    }
    check(!preg_match('~<(main|style|script|test|returned|issued)\b~i', $html), 'Unexpected markup');
    $dom = new DOMDocument();
    $dom->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    check($xpath->query('//form')->length === 3, 'Only two pending returns and allocation');
    $keys = [];
    foreach (['applications/31/return', 'applications/33/return', 'allocate'] as $path) {
        $form = $xpath->query("//form[@action='/finance/corrections/17/$path' and @method='post']")->item(0);
        check($form && str_contains($form->getAttribute('class'), 'ic-noprint'), "Missing or printable $path");
        foreach (['input[@name="csrf" and @value="fixture"]', 'input[@name="idempotency_key" and @type="hidden"]',
            'input[@type="checkbox" and @name="confirm" and @value="1" and @required and not(@checked)]',
            'button[@type="submit"]'] as $field) {
            check($xpath->query('.//' . $field, $form)->length === 1, "$path $field");
        }
        $key = $xpath->evaluate('string(.//input[@name="idempotency_key"]/@value)', $form);
        if ($path === 'allocate') {
            check($key === 'allocation-fixture-key', 'Allocation identity');
            check($xpath->evaluate('string(.//input[@name="source_hash"]/@value)', $form) === 'source-fixture', 'Source identity');
            check($xpath->query('.//select[@name="target_finance_id" and @required]/option[@value="104"]', $form)->length === 1, 'Choose by invoice');
            foreach (['amount_original'=>['decimal', '[0-9٠-٩۰-۹]+([.٫][0-9٠-٩۰-۹]{1,2})?', 20]] as $name => [$mode, $pattern, $max]) {
                check($xpath->query(".//input[@name='$name' and @required and @inputmode='$mode' and @pattern='$pattern' and @maxlength='$max']", $form)->length === 1, $name);
            }
        } else {
            check((bool) preg_match('/^[a-f0-9]{48}$/D', $key) && !in_array($key, $keys, true), 'Unique return identity');
            $keys[] = $key;
            check($xpath->query('.//textarea[@name="reason" and @maxlength="2000" and @required]', $form)->length === 1, 'Required return reason');
            $details = $form->getAttribute('aria-describedby');
            $target = $path === 'applications/31/return' ? 'INV-101' : 'INV-103';
            check($xpath->query("//*[@id='$details']//bdi[text()='$target']")->length === 1, "Wrong replacement for $path");
        }
    }
    $flash = ['correction_error'=>'<rejected>'];
    $viewer = $view->render($document, false);
    check(!preg_match('~<form|source-fixture|allocation-fixture-key~', $viewer), 'Viewer received write controls');
    check(str_contains($viewer, 'role="alert">&lt;rejected&gt;') && str_contains($viewer, esc($history[0]['reason'])), 'Viewer feedback and history');
    unset($document['source_hash']);
    $returns = $view->render($document, true);
    check(substr_count($returns, '<form') === 2 && !str_contains($returns, '/allocate'), 'Missing source must only block allocation');
    $document['applications'] = [];
    $document['source_hash'] = 'source-fixture';
    $empty = $view->render($document, true);
    check(substr_count($empty, '<form') === 1 && str_contains($empty, '/allocate'), 'Empty history still allows first allocation');
}
echo "PASS correction document EN/AR, writer, viewer, returned, missing source and empty history\n";
