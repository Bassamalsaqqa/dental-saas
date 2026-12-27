<?php
// php tests/standalone/ReceiptLinkView.php. Pure in-memory rendering fixture (no DB, network or framework).
if (PHP_SAPI !== 'cli') exit(2);

$root = dirname(__DIR__, 2);
$GLOBALS['rl_locale'] = 'en';
$GLOBALS['rl_catalog'] = [
    'en' => [
        'ReceiptLink' => require $root . '/app/Language/en/ReceiptLink.php',
        'Finance' => require $root . '/app/Language/en/Finance.php',
    ],
    'ar' => [
        'ReceiptLink' => require $root . '/app/Language/ar/ReceiptLink.php',
        'Finance' => require $root . '/app/Language/ar/Finance.php',
    ],
];
$GLOBALS['rl_config'] = (object) ['receiptLinksEnabled' => false];

function lang(string $key, array $args = []): string
{
    [$group, $leaf] = array_pad(explode('.', $key, 2), 2, '');
    $cat = $GLOBALS['rl_catalog'][$GLOBALS['rl_locale']][$group] ?? [];
    $value = $cat;
    foreach (explode('.', $leaf) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $key;
        }
        $value = $value[$part];
    }
    if (!is_string($value)) return $key;
    foreach ($args as $k => $v) {
        $value = str_replace('{' . $k . '}', (string) $v, $value);
    }
    return $value;
}
function esc(mixed $data, string $context = 'html'): string
{
    return htmlspecialchars((string) $data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function site_url(string $path = ''): string
{
    return 'https://clinic.test/' . ltrim($path, '/');
}
function workflow_context_url(string $target, ?string $returnTo = null): string
{
    $url = site_url($target);
    if ($returnTo !== null && $returnTo !== '') {
        $url .= (str_contains($url, '?') ? '&' : '?') . 'return_to=' . rawurlencode($returnTo);
    }
    return $url;
}
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_test_name" value="synthetic-csrf">';
}
function config(string $name): object
{
    return $GLOBALS['rl_config'];
}
function formatDate(string $date): string
{
    return $date;
}
function formatDateTime(string $date): string
{
    return $date;
}
function view(string $name, array $data = []): string
{
    return json_encode(['view' => $name, 'data' => $data], JSON_THROW_ON_ERROR);
}

function session($key) { return ['active_clinic_id'=>7,'user_id'=>8][$key] ?? null; }
require $root . '/app/Libraries/StudioContext.php';
require $root . '/app/Libraries/PatientHistoryReturn.php';
require $root . '/app/Services/InvoiceCorrectionMoney.php';
require $root . '/app/Services/StandaloneReceiptProjection.php';
require $root . '/app/Services/FinanceTreasuryService.php';
require $root . '/app/Services/ClinicSchedulingSettings.php';
require $root . '/app/Services/FinanceWebMoney.php';
require $root . '/app/Services/ProviderCurrencySummary.php';
require $root . '/app/Services/FinanceDocumentSummary.php';

function renderReceiptLink(array $panel, array $record, array $extra = []): string
{
    extract($extra, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__, 2) . '/app/Views/finance/partials/receipt_link.php';
    return (string) ob_get_clean();
}

function assertOk(bool $cond, string $msg): void
{
    if (!$cond) throw new RuntimeException('FAIL: ' . $msg);
}

$baseRecord = [
    'id' => 42,
    'clinic_id' => 7,
    'transaction_type' => 'payment',
    'transaction_date' => '2026-12-20',
    'paid_date' => '2026-12-20',
    'currency' => 'ILS',
    'total_amount' => '200.00',
];
$history = [
    [
        'id' => 1, 'operation' => 'apply', 'business_date' => '2026-12-21',
        'amount_base' => '50.00', 'currency' => 'ILS',
        'invoice_id' => 101, 'invoice_number' => 'INV-101',
        'receipt_id' => 42, 'receipt_number' => 'PAY-42',
        'reason' => 'Internal review reason', 'note' => 'Private staff note',
        'actor_name' => 'Samira Reception', 'created_at' => '2026-12-21 10:15:00',
    ],
];
$choices = [
    'rows' => [
        ['id' => 101, 'number' => 'INV-101', 'date' => '2026-12-10', 'due' => '150.00', 'eligible' => true, 'ineligible_reason' => null],
        ['id' => 102, 'number' => 'INV-102', 'date' => '2026-12-15', 'due' => '300.00', 'eligible' => true, 'ineligible_reason' => null],
    ],
    'page' => 2, 'pages' => 3, 'count' => 215, 'total' => '950.00',
    'uncertain' => false, 'incompatible' => false,
];

$checks = 0;

// 1. Fail-closed defaults (Finding 3 & Finding 9): missing can_edit, writes_enabled, or operations show ZERO write controls
$GLOBALS['rl_locale'] = 'en';
$GLOBALS['rl_config'] = (object) []; // simulate missing receiptLinksEnabled property
$missingGateHtml = renderReceiptLink([
    'funds' => ['free' => 20000, 'linked' => [], 'void' => false],
    'total' => 20000,
    'unit' => 'ILS',
    'choices' => $choices,
    'history' => $history,
], $baseRecord);
assertOk(str_contains($missingGateHtml, lang('ReceiptLink.writesDisabled')), 'Missing config fails closed with paused notice');
assertOk(!str_contains($missingGateHtml, 'data-rl-form='), 'Missing config hides write forms');
assertOk(!str_contains($missingGateHtml, 'name="target"'), 'Missing config hides target select');
assertOk(str_contains($missingGateHtml, 'INV-101'), 'History preserved when missing config');
$checks++;

// 1b. Missing operations array with enabled=true & can_edit=true MUST NOT invent defaults (Finding 9)
$GLOBALS['rl_config'] = (object) ['receiptLinksEnabled' => true];
$noOpsHtml = renderReceiptLink([
    'funds' => ['free' => 20000, 'linked' => [101 => 5000], 'void' => false],
    'total' => 20000,
    'unit' => 'ILS',
    'can_edit' => true,
    'writes_enabled' => true,
    'choices' => $choices,
    'history' => $history,
], $baseRecord);
assertOk(!str_contains($noOpsHtml, 'data-rl-form='), 'Missing operations array invents no default forms');
assertOk(str_contains($noOpsHtml, lang('ReceiptLink.recordedRemainder')), 'Labels remainder as recorded when apply not offered');
assertOk(!str_contains($noOpsHtml, lang('ReceiptLink.available')), 'Does not label remainder as usable when apply not offered');
$checks++;

// 1c. Missing can_edit with writes_enabled=true MUST fail closed (Finding 3)
$noEditHtml = renderReceiptLink([
    'funds' => ['free' => 20000, 'linked' => [], 'void' => false],
    'total' => 20000,
    'unit' => 'ILS',
    'writes_enabled' => true,
    'operations' => ['apply', 'void'],
    'choices' => $choices,
    'history' => $history,
], $baseRecord);
assertOk(!str_contains($noEditHtml, 'data-rl-form='), 'Missing can_edit hides forms');
$checks++;

// 2. Review confirmation branch MUST fail closed when paused or unauthorized (Finding 3)
$pausedReviewHtml = renderReceiptLink([
    'writes_enabled' => false,
    'can_edit' => false,
    'review' => [
        'input' => ['key' => str_repeat('a', 32)],
        'preview' => [
            'identity' => ['P-100', 'Mona', 'Khaled'],
            'operation' => 'apply',
            'amount' => '42.00',
            'unit' => 'ILS',
            'number' => 'PAY-42',
            'changes' => [['number' => 'INV-101', 'before' => '200.00', 'after' => '158.00']],
            'available' => '158.00',
            'reason' => 'Originally recorded separately',
        ],
    ],
    'history' => [],
], $baseRecord);
assertOk(!str_contains($pausedReviewHtml, 'name="confirm"'), 'Paused review hides confirm input');
assertOk(!str_contains($pausedReviewHtml, 'data-rl-confirm-form'), 'Paused review hides confirm form');
assertOk(str_contains($pausedReviewHtml, lang('ReceiptLink.writesDisabled')), 'Paused review shows disabled notice');
$checks++;

// 3. Fully allocated ₪200 receipt CAN offer void when server supplies 'void' in operations (Finding 2)
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $allocatedVoidHtml = renderReceiptLink([
        'funds' => ['free' => 0, 'linked' => [101 => 12000, 102 => 8000], 'refunded' => 0, 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'can_edit' => true,
        'writes_enabled' => true,
        'operations' => ['release', 'void'],
        'choices' => $choices,
        'history' => [
            ['id' => 1, 'operation' => 'apply', 'business_date' => '2026-12-21', 'amount_base' => '120.00', 'currency' => 'ILS', 'invoice_id' => 101, 'invoice_number' => 'INV-101', 'receipt_id' => 42, 'receipt_number' => 'PAY-42', 'reason' => 'Split A'],
            ['id' => 2, 'operation' => 'apply', 'business_date' => '2026-12-21', 'amount_base' => '80.00', 'currency' => 'ILS', 'invoice_id' => 102, 'invoice_number' => 'INV-102', 'receipt_id' => 42, 'receipt_number' => 'PAY-42', 'reason' => 'Split B'],
        ],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(str_contains($allocatedVoidHtml, 'data-rl-op="void"'), "Allocated receipt offers void when server allows ($locale)");
    assertOk(str_contains($allocatedVoidHtml, lang('ReceiptLink.voidWillRestore')), "Void warns about restoring linked invoices ($locale)");
    assertOk(str_contains($allocatedVoidHtml, 'INV-101') && str_contains($allocatedVoidHtml, '120.00 ILS'), "Void lists first linked invoice ($locale)");
    assertOk(str_contains($allocatedVoidHtml, 'INV-102') && str_contains($allocatedVoidHtml, '80.00 ILS'), "Void lists second linked invoice ($locale)");
    assertOk(!str_contains($allocatedVoidHtml, 'ReceiptLink.'), "No leaked keys in allocated void ($locale)");
    $checks++;
}

// 4. All 5 operations rendered in EN and AR when explicitly authorized & enabled, single reason contract (Finding 8)
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $html = renderReceiptLink([
        'funds' => ['free' => 12000, 'linked' => [101 => 5000], 'refunded' => 3000, 'refundable' => 12000, 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'can_edit' => true,
        'writes_enabled' => true,
        'operations' => ['apply', 'move', 'release', 'refund', 'void'],
        'choices' => $choices,
        'history' => $history,
        'clinic_today' => '2026-12-22',
    ], $baseRecord);

    assertOk(!str_contains($html, 'ReceiptLink.'), "No leaked lang keys ($locale)");
    assertOk(str_contains($html, 'name="target"'), "Apply target present ($locale)");
    foreach (['apply', 'move', 'release', 'refund', 'void'] as $op) {
        assertOk(str_contains($html, "data-rl-op=\"$op\""), "Op $op present ($locale)");
    }
    assertOk(!str_contains($html, 'name="note"'), "No duplicate name=note field submitted ($locale)");
    assertOk(!str_contains($html, 'storageKey'), "No sessionStorage key emitted ($locale)");
    assertOk(str_contains($html, 'name="payment_method"'), "Refund method present ($locale)");
    assertOk(str_contains($html, 'name="liquidity_account"'), "Refund account present ($locale)");
    assertOk(str_contains($html, '2026-12-20'), "Original receipt date shown ($locale)");
    assertOk(str_contains($html, '30.00 ILS'), "Already refunded shown ($locale)");
    assertOk(str_contains($html, '215'), "Total open invoice count shown ($locale)");
    assertOk(str_contains($html, 'Samira Reception'), "Audit actor shown ($locale)");
    $checks++;
}

foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $fresh = [
        'funds'=>['free'=>9000, 'refundable'=>9000], 'unit'=>'ILS', 'total'=>9000,
        'operations'=>['apply','refund','void'], 'writes_enabled'=>true, 'can_edit'=>true,
        'choices'=>['page'=>1,'pages'=>1,'count'=>2] + $choices,
    ];
    $record = ['transaction_id'=>'PAY-42'] + $baseRecord;
    $html = renderReceiptLink($fresh, $record);
    assertOk(substr_count($html, 'name="receipt-correction"') === 3
        && !preg_match('/<details[^>]*name="receipt-correction"[^>]* open/', $html), "General correction leaves all choices together ($locale)");
    assertOk(preg_match('~<h2[^>]*id="receipt-correction-heading"[^>]*>.*?#PAY-42.*?90.00 ILS.*?</h2>~s', $html) === 1,
        "Landing identifies the original receipt and net amount ($locale)");
    $apply = renderReceiptLink($fresh, $record, ['requestedOperation'=>'apply']);
    assertOk(str_contains($apply, 'data-rl-op="apply" open'), "Explicit Apply remains open ($locale)");
    $split = renderReceiptLink(['funds'=>['free'=>15001], 'total'=>15001] + $fresh, $record);
    assertOk(preg_match('/id="rl-apply-target"[^>]*>.*?value="101"[^>]*selected/s', $split)
        && preg_match('/id="rl-apply-amount"[^>]*value="150.00"/', $split)
        && preg_match('/id="rl-apply-second"[^>]*>.*?value="102"[^>]*selected/s', $split)
        && preg_match('/id="rl-apply-split"[^>]*value="0.01"/', $split), "Oldest first, exact split ($locale)");
    $blockedFirst = $fresh;
    $blockedFirst['choices']['rows'][0]['eligible'] = false;
    $skip = renderReceiptLink($blockedFirst, $record);
    assertOk(preg_match('/id="rl-apply-target"[^>]*>.*?value="102"[^>]*selected/s', $skip)
        && preg_match('/id="rl-apply-amount"[^>]*value="90.00"/', $skip), "Skip restricted older debt ($locale)");
    $excess = renderReceiptLink(['funds'=>['free'=>50000], 'total'=>50000] + $fresh, $record);
    assertOk(preg_match('/id="rl-apply-amount"[^>]*value="150.00"/', $excess)
        && preg_match('/id="rl-apply-split"[^>]*value="300.00"/', $excess), "Leave excess unapplied ($locale)");
    $retryBlank = renderReceiptLink(['draft'=>['operation'=>'apply','target'=>'','amount'=>'']] + $fresh, $record);
    assertOk(!preg_match('/id="rl-apply-amount"[^>]*value=/', $retryBlank), "No suggestion over blank retry ($locale)");
    $origin = 'patient/5?tab=finances&history_ref=' . str_repeat('a', 32) . '&ledger_page=2';
    $paged = ['choices'=>$choices, 'return_to'=>$origin] + $fresh;
    foreach ([false, true] as $explicit) {
        $rendered = renderReceiptLink($paged, $record, ['requestedOperation'=>$explicit ? 'apply' : null]);
        preg_match_all('/data-rl-pager-link href="([^"]+)"/', $rendered, $links);
        assertOk(count($links[1]) === 2, "Both page directions available ($locale)");
        foreach ($links[1] as $index => $href) {
            $parts = parse_url(html_entity_decode($href));
            parse_str($parts['query'], $query);
            assertOk($query['correct'] === '1' && $query['page'] === ['1','3'][$index]
                && $query['return_to'] === $origin && $parts['fragment'] === 'receipt-links'
                && ($query['receipt_action'] ?? null) === ($explicit ? 'apply' : null), "Pager preserves intent and return ($locale)");
        }
    }
    $blocked = renderReceiptLink(['operations'=>['refund','void']] + $paged, $record, ['requestedOperation'=>'apply']);
    assertOk(!str_contains($blocked, 'data-rl-op="apply"'), "Explicit intent cannot grant Apply ($locale)");
    $retry = renderReceiptLink(['draft'=>['operation'=>'refund','amount'=>'12.00']] + $fresh, $record, ['requestedOperation'=>'apply']);
    assertOk(str_contains($retry, 'data-rl-op="refund" open') && !str_contains($retry, 'id="receipt-correction-heading"'),
        "Restored refund takes precedence ($locale)");
    $notice = renderReceiptLink(['message'=>'locked'] + $fresh, $record);
    assertOk(!str_contains($notice, 'id="receipt-correction-heading"'), "Keep notice focus ($locale)");
    $checks++;
}

// 5. Saved state next-step copy MUST NOT overpromise apply when apply is not in server operations (Finding 9)
$GLOBALS['rl_locale'] = 'en';
$savedNoApplyHtml = renderReceiptLink([
    'message' => 'saved',
    'funds' => ['free' => 10000, 'linked' => [101 => 10000], 'void' => false],
    'total' => 20000,
    'unit' => 'ILS',
    'can_edit' => true,
    'writes_enabled' => true,
    'operations' => ['release'],
    'history' => $history,
], $baseRecord);
assertOk(!str_contains($savedNoApplyHtml, lang('ReceiptLink.continueApply')), 'Does not promise continueApply when apply ineligible');

$savedApplyHtml = renderReceiptLink([
    'message' => 'saved',
    'funds' => ['free' => 10000, 'linked' => [101 => 10000], 'void' => false],
    'total' => 20000,
    'unit' => 'ILS',
    'can_edit' => true,
    'writes_enabled' => true,
    'operations' => ['apply', 'release'],
    'history' => $history,
], $baseRecord);
assertOk(str_contains($savedApplyHtml, lang('ReceiptLink.continueApply')), 'Offers continueApply when server allows apply and funds remain');
assertOk(str_contains($savedApplyHtml, 'receipt_action=apply'), 'Continue Apply provides explicit intent');
$checks++;

// 6. Real refund preview (fixes previous fixture bug!) + apply preview in EN and AR
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $refundReviewHtml = renderReceiptLink([
        'can_edit' => true,
        'writes_enabled' => true,
        'review' => [
            'input' => ['key' => str_repeat('b', 32), 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash'],
            'preview' => [
                'identity' => ['P-100', 'Mona', 'Khaled'],
                'operation' => 'refund',
                'amount' => '50.00',
                'unit' => 'ILS',
                'number' => 'PAY-42',
                'changes' => [['number' => 'INV-101', 'before' => '100.00', 'after' => '150.00']],
                'available' => '150.00',
                'reason' => 'Returning an overpayment',
                'effective_date' => '2026-12-22',
                'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash',
            ],
        ],
        'history' => [],
    ], $baseRecord);
    assertOk(!str_contains($refundReviewHtml, 'ReceiptLink.'), "No leaked keys in refund review ($locale)");
    assertOk(str_contains($refundReviewHtml, lang('ReceiptLink.confirm_refund')), "Actual refund confirm button ($locale)");
    assertOk(str_contains($refundReviewHtml, lang('ReceiptLink.cashChanges')), "Refund shows cash leaving clinic ($locale)");
    assertOk(str_contains($refundReviewHtml, '-50.00 ILS'), "Refund shows signed outgoing amount ($locale)");
    assertOk(!str_contains($refundReviewHtml, lang('ReceiptLink.available')), "Preview must not call the projected balance usable now ($locale)");
    assertOk(str_contains($refundReviewHtml, lang('ReceiptLink.availableAfter')), "Preview identifies funds available after confirmation ($locale)");
    assertOk(str_contains($refundReviewHtml, '150.00 ILS'), "Refund preview shows restored balance ($locale)");
    assertOk(str_contains($refundReviewHtml, 'name="confirm" value="1"'), "Single confirm form rendered ($locale)");
    $checks++;
}

// 7. Split void review shows every restored invoice balance in one confirmation (Finding 2)
$GLOBALS['rl_locale'] = 'en';
$voidReviewHtml = renderReceiptLink([
    'operations' => ['void'],
    'can_edit' => true,
    'writes_enabled' => true,
    'review' => [
        'input' => ['key' => str_repeat('c', 32)],
        'preview' => [
            'identity' => ['P-100', 'Mona', 'Khaled'],
            'operation' => 'void',
            'amount' => '200.00',
            'unit' => 'ILS',
            'number' => 'PAY-42',
            'changes' => [
                ['number' => 'INV-101', 'before' => '130.00', 'after' => '250.00'],
                ['number' => 'INV-102', 'before' => '20.00', 'after' => '100.00'],
            ],
            'reason' => 'Payment was never received',
        ],
    ],
    'history' => [],
], $baseRecord);
assertOk(str_contains($voidReviewHtml, lang('ReceiptLink.confirm_void')), 'Void review shows confirm void');
assertOk(str_contains($voidReviewHtml, lang('ReceiptLink.noRefund')), 'Void review clarifies no refund');
assertOk(str_contains($voidReviewHtml, '250.00 ILS') && str_contains($voidReviewHtml, '100.00 ILS'), 'Void review previews every restored invoice');
$checks++;

// 8. Restricted state uses authoritative reason without stacked generic paragraphs (Finding 9)
$restrictedCustomHtml = renderReceiptLink([
    'restricted' => true,
    'restricted_reason' => 'restrictedNoRefund',
    'history' => [],
], $baseRecord);
assertOk(str_contains($restrictedCustomHtml, lang('ReceiptLink.restrictedNoRefund')), 'Uses authoritative restricted_reason');
assertOk(!str_contains($restrictedCustomHtml, lang('ReceiptLink.restricted')), 'Does not stack generic text over authoritative reason');
assertOk(!str_contains($restrictedCustomHtml, 'name="target"'), 'Restricted hides target input');
$checks++;

// 9. Invoice history discovery link gated on writes_enabled && can_edit (Finding 3)
$GLOBALS['rl_locale'] = 'ar';
$invoiceOpenHtml = renderReceiptLink([
    'history' => $history, 'can_edit' => true, 'writes_enabled' => true,
], ['id' => 101, 'clinic_id' => 7, 'transaction_type' => 'invoice', 'currency' => 'ILS']);
assertOk(str_contains($invoiceOpenHtml, 'finance/42?correct=1#receipt-links'), 'Invoice history links to correction when enabled');
$invoicePausedHtml = renderReceiptLink([
    'history' => $history, 'can_edit' => true, 'writes_enabled' => false,
], ['id' => 101, 'clinic_id' => 7, 'transaction_type' => 'invoice', 'currency' => 'ILS']);
assertOk(!str_contains($invoicePausedHtml, 'correct=1'), 'Invoice history hides correction link when paused');
$checks++;

// 10. Single-payment copy (receipt.php) and printed invoice (invoice.php) never leak internal notes/reasons (Finding 1)
$GLOBALS['rl_locale'] = 'en';
$renderReceiptCopy = static function () use ($root, $history): string {
    $receipt = ['id' => 9, 'payment_date' => '2026-12-20', 'payment_method' => 'cash', 'amount_original' => '100.00', 'currency' => 'ILS', 'amount' => '100.00', 'booked_unit' => 'ILS'];
    $finance = ['id' => 101, 'transaction_id' => 'INV-101'];
    $patient = ['first_name' => 'Mona', 'last_name' => 'Khaled', 'patient_id' => 'P-100'];
    $clinic = ['name' => 'Synthetic Clinic'];
    $payments = [$receipt];
    $receipt_balances = [9 => '400.00'];
    $receipt_links = $history;
    ob_start();
    require $root . '/app/Views/finance/receipt.php';
    return (string) ob_get_clean();
};
if (!function_exists('service')) {
    function service(string $name) {
        return new class { public function getLocale(): string { return $GLOBALS['rl_locale']; } };
    }
}
$receiptCopyOutput = $renderReceiptCopy();
assertOk(!str_contains($receiptCopyOutput, 'Internal review reason'), 'Receipt copy excludes internal correction reason');
assertOk(!str_contains($receiptCopyOutput, 'Private staff note'), 'Receipt copy excludes internal correction note');
assertOk(!str_contains($receiptCopyOutput, 'INV-101') || !str_contains($receiptCopyOutput, '50.00'), 'Receipt copy excludes unrelated allocation');

$renderInvoiceCopy = static function () use ($root, $history): string {
    $finance = ['id' => 101, 'transaction_id' => 'INV-101', 'transaction_type' => 'invoice', 'amount' => '500.00', 'discount_amount' => '0', 'tax_amount' => '0', 'total_amount' => '500.00', 'payment_status' => 'partial', 'payment_method' => 'cash', 'transaction_date' => '2026-12-20', 'description' => 'Crown', 'service_details' => '', 'notes' => ''];
    $patient = null; $examination = null; $clinic = ['name' => 'Synthetic Clinic']; $payments = []; $booked_unit = 'ILS';
    $receipt_links = [
        ...$history,
        ['operation' => 'release', 'business_date' => '2026-12-22', 'amount_base' => '-10.00', 'currency' => 'ILS', 'invoice_id' => 101, 'invoice_number' => 'INV-101', 'receipt_number' => 'PAY-42', 'reason' => 'Internal release reason', 'note' => 'Private release note'],
        ['operation' => 'refund', 'business_date' => '2026-12-22', 'amount_base' => '5.00', 'currency' => 'ILS', 'invoice_id' => 101, 'invoice_number' => 'INV-101', 'receipt_number' => 'PAY-42', 'reason' => 'Internal refund reason', 'note' => 'Private refund note'],
    ];
    ob_start();
    require $root . '/app/Views/finance/invoice.php';
    return (string) ob_get_clean();
};
$invoiceCopyOutput = $renderInvoiceCopy();
assertOk(!str_contains($invoiceCopyOutput, 'Internal release reason') && !str_contains($invoiceCopyOutput, 'Private staff note') && !str_contains($invoiceCopyOutput, 'Internal refund reason'), 'Printed invoice excludes internal correction reasons and notes');
assertOk(str_contains($invoiceCopyOutput, '-10.00 ILS') && str_contains($invoiceCopyOutput, '5.00 ILS'), 'Printed invoice safely handles negative release and positive refund operations');
$checks++;

// 11. JS static safety checks (Findings 4, 6, 7, 8)
$js = file_get_contents($root . '/public/assets/js/studio-finance-controls.js');
assertOk(!str_contains($js, 'sessionStorage'), 'JS uses zero sessionStorage');
assertOk(!str_contains($js, 'localStorage'), 'JS uses zero localStorage');
assertOk(!str_contains($js, '.slice(0, 240)'), 'JS performs zero silent reason truncation');
assertOk(strpos($js, '[data-rl-confirm-form]') < strpos($js, 'if (!forms.length) return;'), 'Confirmation retry protection initializes before edit-form early return');
assertOk(str_contains($js, 'splitExceedsDue') && str_contains($js, 'splitInvoiceRequired') && str_contains($js, 'splitAmountRequired'), 'Split validation checks both legs');
assertOk(str_contains($js, 'event.persisted') && str_contains($js, 'resetReceiptSubmitState'), 'bfcache pageshow resets disabled submit state');
assertOk(str_contains($js, 'fromLinkedCents') && str_contains($js, 'amountExceedsLinked'), 'Refund validates linked cap separately from unassigned refundable');
assertOk(str_contains($js, 'labels.refundFromRequired') && str_contains($js, 'syncRefundHelp'), 'Refund prompts fromSelect when required and updates help text dynamically');
assertOk(str_contains($js, 'openContainingDetails'), 'Validation opens collapsed ancestor details before reportValidity');
assertOk(str_contains($js, 'prefillReleaseAmount'), 'Release prefills single-source linked amount on init');
assertOk(str_contains($js, 'data-rl-back-to-actions') && str_contains($js, 'document.referrer'), 'Preview backToActions preserves invoice page from same-origin referrer');
$checks++;

// 12. Historical unclassified receipt & separate income warnings (R1 reconciliation)
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $unclassifiedHtml = renderReceiptLink([
        'restricted' => true,
        'restricted_reason' => 'restricted',
        'evidence_needed' => 'classify_or_verify_receipt',
        'reviewer_role' => 'finance_editor',
        'recorded_remainder_cents' => 20000,
        'usable_now_cents' => null,
        'classification' => [
            'status' => 'unclassified_historical',
            'requires_classification' => true,
            'can_classify' => true,
        ],
        'funds' => ['free' => 20000, 'recorded_free' => 20000, 'linked' => [], 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'history' => [],
    ], $baseRecord);
    assertOk(str_contains($unclassifiedHtml, lang('ReceiptLink.classifyTitle')), "Shows classification title ($locale)");
    assertOk(str_contains($unclassifiedHtml, lang('ReceiptLink.classifyIncomeWarning')), "Shows strong unrelated-income warning ($locale)");
    assertOk(str_contains($unclassifiedHtml, lang('ReceiptLink.recordedRemainder')), "Shows recorded remainder ($locale)");
    assertOk(str_contains($unclassifiedHtml, lang('ReceiptLink.evidence_classify_or_verify_receipt')), "Shows evidence needed ($locale)");
    assertOk(str_contains($unclassifiedHtml, lang('ReceiptLink.reviewer_finance_editor')), "Shows reviewer role ($locale)");
    assertOk(!str_contains($unclassifiedHtml, 'data-rl-form='), "No dead write form without choices/operations ($locale)");
    assertOk(!str_contains($unclassifiedHtml, 'ReceiptLink.'), "No leaked keys in unclassified view ($locale)");

    $incomeHtml = renderReceiptLink([
        'restricted' => true,
        'restricted_reason' => 'restricted',
        'reviewer_role' => 'clinic_manager',
        'recorded_remainder_cents' => 20000,
        'usable_now_cents' => 0,
        'classification' => [
            'status' => 'classified_income',
            'requires_classification' => false,
            'can_classify' => false,
        ],
        'funds' => ['free' => 20000, 'recorded_free' => 20000, 'linked' => [], 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'history' => [],
    ], $baseRecord);
    assertOk(str_contains($incomeHtml, lang('ReceiptLink.class_classified_income')), "Shows separate income warning ($locale)");
    assertOk(!str_contains($incomeHtml, 'data-rl-form='), "No write form on separate income ($locale)");
    $checks++;
}

foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    foreach (['classified_income', 'classified_advance', 'unclassified_historical', 'linked_funds'] as $status) {
        $linked = $status === 'linked_funds';
        $paused = renderReceiptLink([
            'funds' => ['free' => 15000, 'linked' => $linked ? [101 => 5000] : [],
                'refundable' => 15000, 'refundable_with_release' => 20000],
            'classification' => ['status' => $status],
            'total' => $linked ? 20000 : 15000, 'unit' => 'ILS',
            'writes_enabled' => false, 'can_edit' => true, 'operations' => ['refund', 'apply'],
            'history' => $linked ? $history : [],
        ], $baseRecord);
        foreach (['refundable', 'refundableWithRelease', 'refundableTotalAcrossSources', 'refundMultiSourceHint', 'available'] as $label) {
            assertOk(!str_contains($paused, lang('ReceiptLink.' . $label)), "Paused $status hides $label ($locale)");
        }
        assertOk(str_contains($paused, lang('ReceiptLink.writesDisabled')), "Paused $status shows disabled notice ($locale)");
        assertOk(str_contains($paused, lang('ReceiptLink.recordedRemainder')), "Paused remainder ($locale)");
        assertOk(str_contains($paused, $linked ? 'INV-101' : lang('ReceiptLink.class_' . $status)), "Paused $status ($locale)");
        assertOk(!str_contains($paused, '<form'), "Paused $status has no form ($locale)");
    }
    foreach ([
        ['paid_date' => '2026-12-21', 'transaction_date' => '2026-12-22'],
        ['paid_date' => '2026-12-22', 'transaction_date' => '2026-12-21'],
    ] as $mixedDates) {
        $mixedHtml = renderReceiptLink([
            'funds' => ['free' => 15000, 'linked' => [], 'void' => false],
            'classification' => ['status' => 'unclassified_historical'],
            'total' => 15000, 'unit' => 'ILS',
            'writes_enabled' => false, 'can_edit' => true, 'operations' => [],
            'history' => [], 'clinic_today' => '2026-12-22',
        ], $mixedDates + $baseRecord);
        assertOk(str_contains($mixedHtml, lang('ReceiptLink.crossDayHelp')), "Mixed day shows cross-day help ($locale)");
        assertOk(str_contains($mixedHtml, lang('ReceiptLink.class_unclassified_historical')), "Mixed day keeps unclassified notice ($locale)");
    }
    $checks++;
}

// 13. Fully allocated receipt handles refundable (0) vs refundable_with_release (20000) & fixed clinic-today refund date
$GLOBALS['rl_locale'] = 'en';
$allocRefundHtml = renderReceiptLink([
    'funds' => [
        'free' => 0, 'recorded_free' => 0, 'linked' => [101 => 20000],
        'refunded' => 0, 'net' => 20000, 'refundable' => 0, 'refundable_with_release' => 20000, 'void' => false,
    ],
    'total' => 20000,
    'unit' => 'ILS',
    'can_edit' => true,
    'writes_enabled' => true,
    'operations' => ['move', 'release', 'refund', 'void'],
    'choices' => $choices,
    'history' => $history,
    'clinic_today' => '2026-12-22',
], $baseRecord);
assertOk(str_contains($allocRefundHtml, lang('ReceiptLink.refundableWithRelease')), 'Shows refundable_with_release separately');
assertOk(str_contains($allocRefundHtml, 'data-rl-op="refund"'), 'Offers refund when refundable_with_release > 0');
assertOk(str_contains($allocRefundHtml, 'name="from" required'), 'Requires linked invoice selection when unassigned refundable is 0');
assertOk(str_contains($allocRefundHtml, 'type="hidden" name="payment_date" value="2026-12-22"'), 'Refund date is fixed to clinic today');
assertOk(!str_contains($allocRefundHtml, 'type="date" name="payment_date"'), 'No editable backdate input for refund');
assertOk(str_contains($allocRefundHtml, 'data-rl-refundable-with-release-cents="20000"'), 'Refund form emits refundable_with_release cap');
$refundHelpText = strip_tags(explode('</small>', explode('id="rl-refund-amount-help"', $allocRefundHtml)[1] ?? '')[0]);
assertOk(str_contains($refundHelpText, '200.00 ILS') && !preg_match('/(?<!\d)0\.00 ILS/', $refundHelpText), 'Refund help shows linked release cap instead of 0.00 ILS');
$checks++;

// 13b. Non-restricted unclassified receipt shows historicalBalanceUnavailable & omits patient_advance attestation on void
$unrestrictedUnclassHtml = renderReceiptLink([
    'funds' => ['free' => 20000, 'recorded_free' => 20000, 'linked' => [], 'refunded' => 0, 'void' => false],
    'total' => 20000,
    'unit' => 'ILS',
    'can_edit' => true,
    'writes_enabled' => true,
    'usable_now_cents' => null,
    'recorded_remainder_cents' => 20000,
    'classification' => ['status' => 'unclassified_historical', 'requires_classification' => true, 'can_classify' => true],
    'operations' => ['apply', 'void'],
    'choices' => $choices,
    'history' => [],
    'clinic_today' => '2026-12-22',
], $baseRecord);
assertOk(str_contains($unrestrictedUnclassHtml, esc(lang('Finance.historicalBalanceUnavailable'))), 'Non-restricted unclassified receipt shows unavailable usable funds');
$voidForm = explode('</form>', explode('data-rl-form="void"', $unrestrictedUnclassHtml)[1] ?? '')[0];
assertOk($voidForm !== '' && !str_contains($voidForm, 'name="classification"'), 'Void form never requests patient_advance attestation');
$applyForm = explode('</form>', explode('data-rl-form="apply"', $unrestrictedUnclassHtml)[1] ?? '')[0];
assertOk($applyForm !== '' && str_contains($applyForm, 'name="classification" value="patient_advance"'), 'Apply form requests explicit patient_advance attestation');
$checks++;

// 13c. Preview backToActions preserves return_page > 1
$pageBackHtml = renderReceiptLink([
    'can_edit' => true,
    'writes_enabled' => true,
    'return_page' => 3,
    'review' => [
        'input' => ['key' => str_repeat('e', 32)],
        'preview' => [
            'identity' => ['P-100', 'Mona', 'Khaled'],
            'operation' => 'apply',
            'amount' => '20.00',
            'unit' => 'ILS',
            'number' => 'PAY-42',
            'changes' => [['number' => 'INV-101', 'before' => '150.00', 'after' => '130.00']],
            'available' => '180.00',
            'reason' => 'Originally recorded separately',
        ],
    ],
    'history' => [],
], $baseRecord);
assertOk(str_contains($pageBackHtml, 'correct=1&amp;page=3#receipt-links'), 'backToActions preserves invoice page');
$checks++;

// 13d. Daily receipts hides Correct payment on same-day and cross-page voided gross rows in EN and AR
$GLOBALS['rl_catalog']['en']['FinanceDay'] = require $root . '/app/Language/en/FinanceDay.php';
$GLOBALS['rl_catalog']['ar']['FinanceDay'] = require $root . '/app/Language/ar/FinanceDay.php';
$renderReceiptsToday = static function (array $dayOverrides = []) use ($root): string {
    $day = '2026-12-22';
    $period = ['start_date' => $day, 'end_date' => $day];
    $canCorrect = true;
    $receipts = [
        'currency' => 'ILS',
        'total' => 200.0, 'cash' => 200.0, 'methods' => [], 'count' => 2,
        'day' => $dayOverrides + [
            'totals' => ['gross' => 20000, 'corrections' => 20000, 'refunds' => 0, 'net' => 0],
            'earlier' => 0, 'excluded' => 0, 'undated' => false, 'count' => 2,
            'showRows' => true, 'page' => 1, 'pages' => 1, 'cash' => null,
            'rows' => [
                ['group' => 'gross', 'amount' => 20000, 'movement' => 20000, 'review' => false, 'reference' => 'PAY-VOIDED', 'finance_id' => 77, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'patient_label' => 'Test', 'original_id' => null, 'original_date' => null, 'event_source' => 'direct_transaction', 'currency' => 'ILS', 'amount_original' => 200.0],
                ['group' => 'corrections', 'amount' => -20000, 'movement' => -20000, 'review' => false, 'reference' => 'PAY-VOIDED', 'finance_id' => 77, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'patient_label' => 'Test', 'original_id' => 77, 'original_date' => '2026-12-22', 'event_source' => 'direct_transaction', 'currency' => 'ILS', 'amount_original' => 200.0],
            ],
        ],
    ];
    ob_start();
    require $root . '/app/Views/finance/partials/receipts_today.php';
    return (string) ob_get_clean();
};
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $dayHtml = $renderReceiptsToday();
    assertOk(!str_contains($dayHtml, 'finance/77?correct=1#receipt-links'), "Daily receipts hides Correct payment on same-page voided receipt ($locale)");

    // Cross-page voided receipt (correction row not on current page) uses voided_finance_ids while keeping active receipt 78 eligible.
    $crossPageDayHtml = $renderReceiptsToday([
        'pages' => 2,
        'voided_finance_ids' => [77 => true],
        'rows' => [
            ['group' => 'gross', 'amount' => 20000, 'movement' => 20000, 'review' => false, 'reference' => 'PAY-VOIDED', 'finance_id' => 77, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'patient_label' => 'Test', 'original_id' => null, 'original_date' => null, 'event_source' => 'direct_transaction', 'currency' => 'ILS', 'amount_original' => 200.0],
            ['group' => 'gross', 'amount' => 15000, 'movement' => 15000, 'review' => false, 'reference' => 'PAY-ACTIVE', 'finance_id' => 78, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'patient_label' => 'Test', 'original_id' => null, 'original_date' => null, 'event_source' => 'direct_transaction', 'currency' => 'ILS', 'amount_original' => 150.0],
        ],
    ]);
    $decodedDayHtml = html_entity_decode($crossPageDayHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    assertOk(!str_contains($decodedDayHtml, 'finance/77?return_to=finance%3Fstart_date%3D2026-12-22%26end_date%3D2026-12-22&correct=1#receipt-links'), "Daily receipts hides Correct payment on cross-page voided receipt ($locale)");
    assertOk(!str_contains($crossPageDayHtml, 'finance-day-correct" href="https://clinic.test/finance/77'), "Daily receipts hides Correct payment link on cross-page voided receipt ($locale)");
    assertOk(str_contains($decodedDayHtml, 'finance/78?return_to=finance%3Fstart_date%3D2026-12-22%26end_date%3D2026-12-22&correct=1#receipt-links'), "Daily receipts keeps Correct payment with return_to on active receipt ($locale)");
}
$checks++;

// 14. Review preview displays released_links and classified advance badge
$releasedReviewHtml = renderReceiptLink([
    'can_edit' => true,
    'writes_enabled' => true,
    'review' => [
        'input' => ['key' => str_repeat('d', 32)],
        'preview' => [
            'identity' => ['P-100', 'Mona', 'Khaled'],
            'operation' => 'void',
            'amount' => '200.00',
            'unit' => 'ILS',
            'number' => 'PAY-42',
            'classification' => 'patient_advance',
            'released_links' => [['invoice_id' => 101, 'invoice_number' => 'INV-101', 'amount' => '200.00']],
            'changes' => [['number' => 'INV-101', 'before' => '300.00', 'after' => '500.00']],
            'reason' => 'Recorded twice by mistake',
        ],
    ],
    'history' => [],
], $baseRecord);
assertOk(str_contains($releasedReviewHtml, lang('ReceiptLink.releasedLinksHeading')), 'Review shows released links heading');
assertOk(str_contains($releasedReviewHtml, 'INV-101') && str_contains($releasedReviewHtml, '200.00 ILS'), 'Review lists released link amount');
assertOk(str_contains($releasedReviewHtml, lang('ReceiptLink.class_classified_advance')), 'Review displays verified advance label');
$checks++;

// 15. Paired ActivityLog receipt event keys in EN and AR
$enLog = require $root . '/app/Language/en/ActivityLog.php';
$arLog = require $root . '/app/Language/ar/ActivityLog.php';
foreach (['action_receipt_apply', 'action_receipt_move', 'action_receipt_release', 'action_receipt_classify', 'action_void', 'action_refund'] as $key) {
    assertOk(!empty($enLog[$key]) && is_string($enLog[$key]), "ActivityLog EN has $key");
    assertOk(!empty($arLog[$key]) && is_string($arLog[$key]), "ActivityLog AR has $key");
}
$checks++;

// 16. Standalone payment invoice.php renders standalone_receipt projection (200 receipt, 50 refund, 150 net),
// deduplicates the same refund across receipt_links & payments, distinguishes multiple refunds, and blocks leaks/unrelated rows.
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $renderPaymentPrint = static function (array $overrides = []) use ($root): string {
        $finance = [
            'id' => 42, 'clinic_id' => 7, 'transaction_id' => 'PAY-42', 'transaction_type' => 'payment',
            'amount' => '200.00', 'discount_amount' => '0', 'tax_amount' => '0', 'total_amount' => '200.00',
            'payment_status' => 'paid', 'payment_method' => 'cash', 'transaction_date' => '2026-12-20',
            'created_at' => '2026-12-20 09:00:00', 'description' => 'Patient advance', 'service_details' => '', 'notes' => '',
        ];
        $patient = ['first_name' => 'Mona', 'last_name' => 'Khaled', 'patient_id' => 'P-100', 'phone' => '0599000000', 'email' => ''];
        $examination = null;
        $clinic = ['name' => 'Synthetic Clinic'];
        $booked_unit = 'ILS';
        $standalone_receipt = [
            'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00',
            'refund_base' => '50.00', 'net_base' => '150.00',
            'allocated_base' => '0.00', 'available_base' => '150.00', 'refundable_base' => '150.00',
        ];
        $receipt_links = [
            [
                'id' => 10, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42',
                'void_payment_id' => 88, 'operation' => 'refund', 'amount_base' => '50.00',
                'currency' => 'ILS', 'business_date' => '2026-12-22',
                'reason' => 'Secret internal reason', 'note' => 'Private staff note',
            ],
            [
                'id' => 10, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42',
                'void_payment_id' => 88, 'operation' => 'refund', 'amount_base' => '50.00',
                'currency' => 'ILS', 'business_date' => '2026-12-22',
            ],
            [
                'id' => 11, 'receipt_id' => 999, 'invoice_id' => 999, 'receipt_number' => 'PAY-999',
                'invoice_number' => 'INV-999', 'operation' => 'apply', 'amount_base' => '75.00',
                'currency' => 'ILS', 'business_date' => '2026-12-22',
            ],
        ];
        $payments = [
            [
                'id' => 88, 'finance_id' => 42, 'type' => 'refund', 'amount' => '50.00', 'booked_unit' => 'ILS',
                'payment_method' => 'cash', 'payment_date' => '2026-12-22',
                'creator_first_name' => 'Samira', 'creator_last_name' => 'Reception',
                'notes' => 'Hidden payment correction note',
            ],
            [
                'id' => 89, 'finance_id' => 999, 'type' => 'payment', 'amount' => '75.00', 'booked_unit' => 'ILS',
                'payment_method' => 'cash', 'payment_date' => '2026-12-22', 'notes' => 'Other receipt note',
            ],
        ];
        $finance = ($overrides['dates'] ?? []) + $finance;
        extract($overrides, EXTR_OVERWRITE);
        if (!empty($sourceReviewRequired)) {
            $finance['transaction_type'] = 'invoice';
            $finance['service_type'] = 'private service';
            $payments = $receipt_links = [];
        }
        ob_start();
        require $root . '/app/Views/finance/invoice.php';
        return (string) ob_get_clean();
    };

    foreach ([[], [
        ['entered_in_error'=>1,'procedure_name'=>'private procedure','invoice_price'=>'15.00','currency'=>'ILS'],
        ['procedure_name'=>'unaffected service','invoice_price'=>'35.00','currency'=>'ILS'],
    ]] as $lines) {
        $copy = json_decode($renderPaymentPrint(['sourceReviewRequired'=>true,'billed_clinical_charge_lines'=>$lines]), true);
        $fields = $copy['data']['sections'][0][1];
        assertOk(($fields['Finance.source'] ?? '') === lang('Finance.sourceReviewRequired')
            && !str_contains(json_encode($copy), 'private ')
            && (!$lines || str_contains(json_encode($copy), 'unaffected service')), "Reviewed invoice warning and redaction ($locale)");
    }
    foreach ([
        ['2026-09-19', ['Finance.collectedOn'=>'2026-09-19', 'Finance.postedOn'=>'2026-09-20']],
        ['2026-09-20', ['Finance.collectedAndPostedOn'=>'2026-09-20']],
        [null, ['Finance.collectedOn'=>lang('Finance.unknown'), 'Finance.postedOn'=>'2026-09-20']],
        ['2026-02-30', ['Finance.collectedOn'=>lang('Finance.unknown'), 'Finance.postedOn'=>'2026-09-20']],
    ] as [$paid, $expected]) {
        $dates = ['paid_date'=>$paid, 'transaction_date'=>'2026-09-20', 'created_at'=>'2026-09-20 09:15:00'];
        $copy = json_decode($renderPaymentPrint(compact('dates')), true, 512, JSON_THROW_ON_ERROR);
        $fields = $copy['data']['sections'][0][1];
        $expected['Finance.recordedAt'] = $dates['created_at'];
        $keys = ['Finance.collectedOn','Finance.postedOn','Finance.collectedAndPostedOn','Finance.recordedAt',
            'Finance.transactionDate','Finance.printCreatedAt'];
        assertOk(array_intersect_key($fields, array_flip($keys)) === $expected, "Payment dates ($locale, $paid)");
    }
    $paymentPrintOut = $renderPaymentPrint();
    $decoded = json_decode($paymentPrintOut, true, 512, JSON_THROW_ON_ERROR);
    $sections = $decoded['data']['sections'] ?? [];
    $detailsSection = null;
    $summarySection = null;
    $historySections = [];
    foreach ($sections as [$secTitle, $secFields]) {
        if ($secTitle === lang('Finance.transactionDetails')) {
            $detailsSection = $secFields;
        }
        if ($secTitle === lang('Finance.transactionSummary')) {
            $summarySection = $secFields;
        }
        if ($secTitle === lang('ReceiptLink.refunded') || $secTitle === lang('ReceiptLink.voided') || $secTitle === lang('Finance.paymentHistory')) {
            $historySections[] = [$secTitle, $secFields];
        }
    }
    assertOk(is_array($detailsSection) && ($detailsSection['Finance.status'] ?? null) === lang('ReceiptLink.partiallyRefunded') && lang('ReceiptLink.partiallyRefunded') !== 'ReceiptLink.partiallyRefunded', "Partial refund shows partially refunded status distinct from paid and voided ($locale)");
    assertOk(is_array($summarySection) && ($summarySection['Finance.totalAmountUpper'] ?? null) === '200.00 ILS', "Shows 200 receipt ($locale)");
    assertOk(($summarySection['Finance.linkedRefund'] ?? null) === '50.00 ILS', "Shows linked refund total ($locale)");
    assertOk(($summarySection['ReceiptLink.netBacked'] ?? null) === '150.00 ILS' && lang('ReceiptLink.netBacked') !== 'ReceiptLink.netBacked', "Shows explicit 150 net ($locale)");
    assertOk(($summarySection['ReceiptLink.recordedRemainder'] ?? null) === '150.00 ILS' && lang('ReceiptLink.recordedRemainder') !== 'ReceiptLink.recordedRemainder', "Shows recorded remainder ($locale)");
    assertOk(count($historySections) === 1 && ($historySections[0][1]['Finance.amount'] ?? null) === '-50.00 ILS', "Same refund appears once via void_payment_id ($locale)");
    assertOk(!array_key_exists('Finance.notes', $historySections[0][1]), "Omits Finance.notes on standalone receipt ($locale)");
    assertOk(!str_contains($paymentPrintOut, 'Secret internal reason') && !str_contains($paymentPrintOut, 'Private staff note'), "No leaked link reason/note ($locale)");
    assertOk(!str_contains($paymentPrintOut, 'Hidden payment correction note'), "No leaked payment notes on standalone receipt ($locale)");
    assertOk(!str_contains($paymentPrintOut, 'PAY-999') && !str_contains($paymentPrintOut, 'INV-999') && !str_contains($paymentPrintOut, '75.00 ILS'), "No unrelated receipt/payment entries ($locale)");

    // Proven voided standalone receipt shows ReceiptLink.voided in transactionDetails while retaining original receipt details,
    // deduplicating the void entry, and hiding private notes.
    $voidPrintOut = $renderPaymentPrint([
        'standalone_receipt' => [
            'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '200.00',
            'refund_base' => '0.00', 'net_base' => '0.00',
            'allocated_base' => '0.00', 'available_base' => '0.00', 'refundable_base' => '0.00',
        ],
        'receipt_links' => [
            [
                'id' => 40, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42',
                'void_payment_id' => 95, 'operation' => 'void', 'amount_base' => '200.00',
                'currency' => 'ILS', 'business_date' => '2026-12-22',
                'reason' => 'Mistaken double entry', 'note' => 'Private void note',
            ],
        ],
        'payments' => [
            [
                'id' => 95, 'finance_id' => 42, 'type' => 'void', 'amount' => '200.00', 'booked_unit' => 'ILS',
                'payment_method' => 'cash', 'payment_date' => '2026-12-22',
                'creator_first_name' => 'Samira', 'creator_last_name' => 'Reception',
                'notes' => 'Mistaken double entry\nPrivate void note',
            ],
        ],
    ]);
    $voidDecoded = json_decode($voidPrintOut, true, 512, JSON_THROW_ON_ERROR);
    $voidDetails = $voidSummary = null;
    $voidHistory = [];
    foreach ($voidDecoded['data']['sections'] ?? [] as [$secTitle, $secFields]) {
        if ($secTitle === lang('Finance.transactionDetails')) $voidDetails = $secFields;
        if ($secTitle === lang('Finance.transactionSummary')) $voidSummary = $secFields;
        if ($secTitle === lang('ReceiptLink.voided') || $secTitle === lang('Finance.paymentHistory')) {
            $voidHistory[] = [$secTitle, $secFields];
        }
    }
    assertOk(($voidDetails['Finance.status'] ?? null) === lang('ReceiptLink.voided') && lang('ReceiptLink.voided') !== 'ReceiptLink.voided', "Proven voided receipt shows ReceiptLink.voided status ($locale)");
    assertOk(($voidDetails['Finance.postedOn'] ?? null) === '2026-12-20'
        && ($voidDetails['Finance.collectedOn'] ?? null) === lang('Finance.unknown')
        && ($voidDetails['Finance.paymentMethodLabel'] ?? null) === lang('Finance.cash')
        && ($voidDetails['Finance.currency'] ?? null) === 'ILS'
        && ($voidDetails['Finance.description'] ?? null) === 'Patient advance', "Voided receipt retains original historical details ($locale)");
    assertOk(($voidSummary['Finance.totalAmountUpper'] ?? null) === '200.00 ILS'
        && ($voidSummary['Finance.linkedVoid'] ?? null) === '200.00 ILS'
        && ($voidSummary['ReceiptLink.netBacked'] ?? null) === '0.00 ILS', "Voided summary shows 200 voided and 0.00 net ($locale)");
    assertOk(count($voidHistory) === 1 && ($voidHistory[0][1]['Finance.amount'] ?? null) === '-200.00 ILS', "Voided entry appears once without duplicate ($locale)");
    assertOk(!array_key_exists('Finance.notes', $voidHistory[0][1]) && !str_contains($voidPrintOut, 'Mistaken double entry') && !str_contains($voidPrintOut, 'Private void note'), "Voided receipt hides private notes and reasons ($locale)");

    // Missing or contradictory evidence on voided/unknown projection fails closed (neither Paid nor ReceiptLink.voided).
    foreach ([
        'missing projection on void link' => [
            'standalone_receipt' => null,
            'receipt_links' => [['id' => 41, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42', 'operation' => 'void', 'amount_base' => '200.00', 'currency' => 'ILS', 'business_date' => '2026-12-22']],
            'payments' => [],
        ],
        'contradictory partial void projection' => [
            'standalone_receipt' => [
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '100.00',
                'refund_base' => '0.00', 'net_base' => '100.00',
                'allocated_base' => '0.00', 'available_base' => '100.00', 'refundable_base' => '100.00',
            ],
            'receipt_links' => [],
            'payments' => [],
        ],
    ] as $caseLabel => $caseOverrides) {
        $failClosedDecoded = json_decode($renderPaymentPrint($caseOverrides), true, 512, JSON_THROW_ON_ERROR);
        $failClosedDetails = null;
        foreach ($failClosedDecoded['data']['sections'] ?? [] as [$secTitle, $secFields]) {
            if ($secTitle === lang('Finance.transactionDetails')) $failClosedDetails = $secFields;
        }
        assertOk(($failClosedDetails['Finance.status'] ?? null) === lang('Finance.historicalBalanceUnavailable'), "Fails closed on $caseLabel ($locale)");
        assertOk(($failClosedDetails['Finance.postedOn'] ?? null) === '2026-12-20' && ($failClosedDetails['Finance.currency'] ?? null) === 'ILS', "Retains original historical details on $caseLabel ($locale)");
    }

    // Reverse-order equal same-day refunds match exclusively by void_payment_id === id (never by amount/date/order).
    $reverseRefundsOut = $renderPaymentPrint([
        'receipt_links' => [
            ['id' => 21, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42', 'void_payment_id' => 91, 'operation' => 'refund', 'amount_base' => '25.00', 'currency' => 'ILS', 'business_date' => '2026-12-22'],
            ['id' => 22, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42', 'void_payment_id' => 92, 'operation' => 'refund', 'amount_base' => '25.00', 'currency' => 'ILS', 'business_date' => '2026-12-22'],
        ],
        'payments' => [
            ['id' => 92, 'finance_id' => 42, 'type' => 'refund', 'amount' => '25.00', 'booked_unit' => 'ILS', 'payment_method' => 'card', 'payment_date' => '2026-12-22', 'notes' => 'Internal 2'],
            ['id' => 91, 'finance_id' => 42, 'type' => 'refund', 'amount' => '25.00', 'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-22', 'notes' => 'Internal 1'],
        ],
    ]);
    $reverseDecoded = json_decode($reverseRefundsOut, true, 512, JSON_THROW_ON_ERROR);
    $reverseRefundSections = array_values(array_filter(
        $reverseDecoded['data']['sections'] ?? [],
        static fn(array $s): bool => $s[0] === lang('ReceiptLink.refunded') || $s[0] === lang('Finance.paymentHistory')
    ));
    assertOk(count($reverseRefundSections) === 2, "Reverse-order equal refunds emit two merged entries ($locale)");
    assertOk(($reverseRefundSections[0][1]['Finance.paymentRecordReference'] ?? null) === '#91' && ($reverseRefundSections[0][1]['Finance.method'] ?? null) === lang('Finance.cash'), "Link 21 matches payment #91 cash ($locale)");
    assertOk(($reverseRefundSections[1][1]['Finance.paymentRecordReference'] ?? null) === '#92' && ($reverseRefundSections[1][1]['Finance.method'] ?? null) === lang('Finance.card'), "Link 22 matches payment #92 card ($locale)");
    assertOk(!str_contains($reverseRefundsOut, 'Internal 1') && !str_contains($reverseRefundsOut, 'Internal 2'), "Reverse-order refunds never leak notes ($locale)");

    // Different IDs with equal same-day amounts NEVER combine.
    $differentIdsOut = $renderPaymentPrint([
        'receipt_links' => [
            ['id' => 21, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42', 'void_payment_id' => 91, 'operation' => 'refund', 'amount_base' => '25.00', 'currency' => 'ILS', 'business_date' => '2026-12-22'],
        ],
        'payments' => [
            ['id' => 92, 'finance_id' => 42, 'type' => 'refund', 'amount' => '25.00', 'booked_unit' => 'ILS', 'payment_method' => 'card', 'payment_date' => '2026-12-22'],
        ],
    ]);
    $differentDecoded = json_decode($differentIdsOut, true, 512, JSON_THROW_ON_ERROR);
    $differentSections = array_values(array_filter(
        $differentDecoded['data']['sections'] ?? [],
        static fn(array $s): bool => $s[0] === lang('ReceiptLink.refunded') || $s[0] === lang('Finance.paymentHistory')
    ));
    assertOk(count($differentSections) === 2, "Equal same-day refunds with different IDs never combine ($locale)");
    assertOk($differentSections[0][0] === lang('ReceiptLink.refunded') && $differentSections[1][0] === lang('Finance.paymentHistory') && ($differentSections[1][1]['Finance.paymentRecordReference'] ?? null) === '#92', "Preserves distinct link and payment #92 ($locale)");

    // Missing void_payment_id / missing payment id NEVER guesses a match and never fabricates #0.
    $missingIdOut = $renderPaymentPrint([
        'receipt_links' => [
            ['id' => null, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42', 'operation' => 'refund', 'amount_base' => '50.00', 'currency' => 'ILS', 'business_date' => '2026-12-22'],
        ],
        'payments' => [
            ['id' => null, 'finance_id' => 42, 'type' => 'refund', 'amount' => '50.00', 'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-22'],
        ],
    ]);
    $missingIdDecoded = json_decode($missingIdOut, true, 512, JSON_THROW_ON_ERROR);
    $missingIdSections = array_values(array_filter(
        $missingIdDecoded['data']['sections'] ?? [],
        static fn(array $s): bool => $s[0] === lang('ReceiptLink.refunded') || $s[0] === lang('Finance.paymentHistory')
    ));
    assertOk(count($missingIdSections) === 2, "Missing identity does not guess match by amount/currency/date ($locale)");
    assertOk(($missingIdSections[1][1]['Finance.paymentRecordReference'] ?? null) === lang('Finance.unknown'), "Missing payment id displays unknown instead of fabricating #0 ($locale)");

    // Missing currency on matched link or standalone payment never fabricates a unit and never counts twice.
    $missingCurrMatchedOut = $renderPaymentPrint([
        'standalone_receipt' => [
            'currency' => null, 'original_base' => null, 'void_base' => null, 'refund_base' => null,
            'net_base' => null, 'allocated_base' => null, 'available_base' => null, 'refundable_base' => null,
        ],
        'receipt_links' => [
            ['id' => 31, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'PAY-42', 'void_payment_id' => 93, 'operation' => 'refund', 'amount_base' => '50.00', 'currency' => null, 'business_date' => '2026-12-22'],
        ],
        'payments' => [
            ['id' => 93, 'finance_id' => 42, 'type' => 'refund', 'amount' => '50.00', 'booked_unit' => 'ILS', 'currency' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-22'],
        ],
    ]);
    $missingCurrDecoded = json_decode($missingCurrMatchedOut, true, 512, JSON_THROW_ON_ERROR);
    $missingCurrHistory = array_values(array_filter(
        $missingCurrDecoded['data']['sections'] ?? [],
        static fn(array $s): bool => $s[0] === lang('ReceiptLink.refunded') || $s[0] === lang('Finance.paymentHistory')
    ));
    assertOk(count($missingCurrHistory) === 1, "Matched void_payment_id with missing currency still deduplicates to one entry ($locale)");
    assertOk(($missingCurrHistory[0][1]['Finance.amount'] ?? null) === lang('Finance.historicalBalanceUnavailable'), "Missing currency on matched link displays unavailable without fabricating ILS ($locale)");

    $missingPayUnitOut = $renderPaymentPrint([
        'receipt_links' => [],
        'payments' => [
            ['id' => 94, 'finance_id' => 42, 'type' => 'refund', 'amount' => '50.00', 'booked_unit' => null, 'currency' => 'USD', 'payment_method' => 'cash', 'payment_date' => '2026-12-22'],
        ],
    ]);
    $missingPayDecoded = json_decode($missingPayUnitOut, true, 512, JSON_THROW_ON_ERROR);
    $missingPayHistory = array_values(array_filter(
        $missingPayDecoded['data']['sections'] ?? [],
        static fn(array $s): bool => $s[0] === lang('Finance.paymentHistory')
    ));
    assertOk(count($missingPayHistory) === 1 && ($missingPayHistory[0][1]['Finance.amount'] ?? null) === lang('Finance.historicalBalanceUnavailable'), "Missing booked_unit never falls back to raw currency ($locale)");
    assertOk(!str_contains($missingPayUnitOut, '50.00 USD'), "Never fabricates USD from payment.currency when booked_unit is missing ($locale)");

    // Unknown standalone projection fields render historicalBalanceUnavailable instead of fabricating 0.00.
    $unknownPrintOut = $renderPaymentPrint([
        'standalone_receipt' => [
            'currency' => null, 'original_base' => null, 'void_base' => null, 'refund_base' => null,
            'net_base' => null, 'allocated_base' => null, 'available_base' => null, 'refundable_base' => null,
        ],
        'receipt_links' => [],
        'payments' => [],
    ]);
    $unknownDecoded = json_decode($unknownPrintOut, true, 512, JSON_THROW_ON_ERROR);
    $unknownSummary = null;
    foreach ($unknownDecoded['data']['sections'] ?? [] as [$secTitle, $secFields]) {
        if ($secTitle === lang('Finance.transactionSummary')) {
            $unknownSummary = $secFields;
        }
    }
    assertOk(($unknownSummary['ReceiptLink.netBacked'] ?? null) === lang('Finance.historicalBalanceUnavailable'), "Unknown standalone projection displays unavailable ($locale)");
    $checks++;
}

// 17. Draft hydration validates choices (rejecting stale selections) and marks pagination/back hooks in EN and AR.
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $draftHtml = renderReceiptLink([
        'funds' => ['free' => 20000, 'linked' => [], 'refunded' => 0, 'refundable' => 20000, 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'can_edit' => true,
        'writes_enabled' => true,
        'operations' => ['apply', 'refund', 'void'],
        'choices' => $choices,
        'history' => [],
        'draft' => [
            'operation' => 'apply',
            'target' => '102',
            'amount' => '٥٠٫٠٠',
            'second' => '999', // stale/not on this page
            'split' => '25.00',
            'reason' => lang('ReceiptLink.reasonSeparate') . ' — Case 12',
        ],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(str_contains($draftHtml, 'data-rl-has-draft="1"'), "Hydrated valid draft marks form ($locale)");
    assertOk(str_contains($draftHtml, 'value="50.00"'), "Normalizes valid draft amount ($locale)");
    assertOk(str_contains($draftHtml, 'value="102" dir="ltr"') && preg_match('/value="102"[^>]*selected/', $draftHtml), "Restores valid target on current page ($locale)");
    assertOk(!preg_match('/value="999"/', $draftHtml), "Never fabricates stale target option ($locale)");
    assertOk(str_contains($draftHtml, esc(lang('ReceiptLink.staleDraftTarget'))), "Warns on stale/off-page invoice selection ($locale)");
    assertOk(str_contains($draftHtml, 'data-rl-pager-link'), "Marks pagination links for dirty guard ($locale)");
    assertOk(str_contains($draftHtml, 'data-rl-cancel="edit"'), "Marks edit cancel link for dirty guard ($locale)");
    assertOk(!str_contains($draftHtml, 'ReceiptLink.'), "No leaked keys in draft hydration ($locale)");

    $staleFromHtml = renderReceiptLink([
        'funds' => ['free' => 5000, 'linked' => [101 => 15000], 'refunded' => 0, 'refundable' => 5000, 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'can_edit' => true,
        'writes_enabled' => true,
        'operations' => ['move', 'release', 'void'],
        'choices' => $choices,
        'history' => $history,
        'draft' => [
            'operation' => 'release',
            'from' => '888', // no longer linked
            'amount' => '10.00',
            'reason' => lang('ReceiptLink.reasonRelease'),
        ],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(str_contains($staleFromHtml, esc(lang('ReceiptLink.staleDraftFrom'))), "Warns on stale linked source ($locale)");
    assertOk(!str_contains($staleFromHtml, 'value="888"'), "Never fabricates stale source option ($locale)");
    $checks++;
}

// 18. JS source checks for capturing invalid handler, discard warning, and zero storage/private URL leaks.
$jsUpdated = file_get_contents($root . '/public/assets/js/studio-finance-controls.js');
assertOk(str_contains($jsUpdated, "addEventListener('invalid'") && str_contains($jsUpdated, 'true)'), 'Captures invalid event in capture phase before focus');
assertOk(str_contains($jsUpdated, 'confirmDiscard') && str_contains($jsUpdated, 'beforeunload'), 'Warns before discarding material edits');
assertOk(!str_contains($jsUpdated, 'localStorage') && !str_contains($jsUpdated, 'sessionStorage'), 'No browser storage used');
$checks++;

// 19. Explicit classify / reclassify progressive disclosure and preview in EN & AR (never pre-checked, hidden once history exists)
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $unclassifiedPanel = [
        'funds' => ['free' => 20000, 'recorded_free' => 20000, 'linked' => [], 'refunded' => 0, 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'can_edit' => true,
        'writes_enabled' => true,
        'usable_now_cents' => null,
        'recorded_remainder_cents' => 20000,
        'classification' => ['status' => 'unclassified_historical', 'requires_classification' => true, 'can_classify' => true],
        'operations' => ['apply', 'void'],
        'choices' => $choices,
        'history' => [],
        'clinic_today' => '2026-12-22',
    ];
    $unclassChoicesHtml = renderReceiptLink($unclassifiedPanel, $baseRecord);
    unset($unclassifiedPanel['choices']);
    $initial = renderReceiptLink($unclassifiedPanel, $baseRecord);
    assertOk(str_contains($initial, lang('ReceiptLink.classifyWarning')) && str_contains($initial, lang('ReceiptLink.classify')),
        "Explains the missing classification on first view ($locale)");
    foreach ([$initial, $unclassChoicesHtml] as $page) {
        assertOk(substr_count($page, 'data-rl-form="classify"') === 1, "One classification form ($locale)");
    }
    $closedPanel = $unclassifiedPanel;
    $closedPanel['classification']['closed'] = true;
    $closedPanel['classification']['can_classify'] = false;
    $closed = renderReceiptLink($closedPanel, $baseRecord);
    assertOk(str_contains($closed, lang('ReceiptLink.classificationClosed')) && !str_contains($closed, 'data-rl-form="classify"')
        && str_contains($closed, 'receipt_action=void'), "Closed period explains unavailable classification and retains other actions ($locale)");
    foreach (['can_edit'=>false, 'writes_enabled'=>false, 'history'=>$history] as $key=>$value) {
        $denied = renderReceiptLink([$key=>$value] + $unclassifiedPanel, $baseRecord);
        assertOk(!str_contains($denied, 'data-rl-form="classify"'), "Classification blocked by $key ($locale)");
    }
    $classifyForm = explode('</form>', explode('data-rl-form="classify"', $unclassChoicesHtml)[1] ?? '')[0];
    assertOk($classifyForm !== '', "Renders explicit classify form for unclassified historical receipt ($locale)");
    assertOk(str_contains($classifyForm, 'value="patient_advance"') && str_contains($classifyForm, 'value="separate_income"'), "Offers both classification choices ($locale)");
    assertOk(!str_contains($classifyForm, ' checked'), "Never pre-selects classification attestation ($locale)");
    assertOk(!str_contains($unclassChoicesHtml, lang('ReceiptLink.classifyUnavailable')), "Removes dead classifyUnavailable copy ($locale)");
    assertOk(!str_contains($unclassChoicesHtml, 'ReceiptLink.'), "No leaked keys in classify choices ($locale)");

    $reclassIncomeHtml = renderReceiptLink([
        'restricted' => true,
        'restricted_reason' => 'class_classified_income',
        'reviewer_role' => 'finance_editor',
        'recorded_remainder_cents' => 20000,
        'usable_now_cents' => 0,
        'can_edit' => true,
        'writes_enabled' => true,
        'classification' => ['status' => 'classified_income', 'requires_classification' => false, 'can_classify' => true],
        'funds' => ['free' => 20000, 'recorded_free' => 20000, 'linked' => [], 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'history' => [],
    ], $baseRecord);
    assertOk(str_contains($reclassIncomeHtml, lang('ReceiptLink.class_classified_income')), "Shows separate income status ($locale)");
    assertOk(!str_contains($reclassIncomeHtml, 'name="target"'), "Never exposes spending target on separate income ($locale)");
    $reclassForm = explode('</form>', explode('data-rl-form="classify"', $reclassIncomeHtml)[1] ?? '')[0];
    assertOk($reclassForm !== '' && str_contains($reclassForm, 'value="patient_advance"') && !str_contains($reclassForm, 'value="separate_income"'), "Separate income offers flip to patient_advance only ($locale)");
    assertOk(!str_contains($reclassForm, ' checked'), "Never pre-checks reclassify radio ($locale)");

    $reclassAdvanceHtml = renderReceiptLink([
        'funds' => ['free' => 20000, 'recorded_free' => 20000, 'linked' => [], 'refunded' => 0, 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'can_edit' => true,
        'writes_enabled' => true,
        'usable_now_cents' => 20000,
        'recorded_remainder_cents' => 20000,
        'classification' => ['status' => 'classified_advance', 'requires_classification' => false, 'can_classify' => true],
        'operations' => ['apply', 'refund', 'void'],
        'choices' => $choices,
        'history' => [],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    $advForm = explode('</form>', explode('data-rl-form="classify"', $reclassAdvanceHtml)[1] ?? '')[0];
    assertOk($advForm !== '' && str_contains($advForm, 'value="separate_income"') && !str_contains($advForm, 'value="patient_advance"'), "Unlinked classified advance offers flip to separate_income only ($locale)");

    $linkedAdvanceHtml = renderReceiptLink([
        'funds' => ['free' => 10000, 'recorded_free' => 10000, 'linked' => [101 => 10000], 'refunded' => 0, 'void' => false],
        'total' => 20000,
        'unit' => 'ILS',
        'can_edit' => true,
        'writes_enabled' => true,
        'usable_now_cents' => 10000,
        'recorded_remainder_cents' => 10000,
        'classification' => ['status' => 'classified_advance', 'requires_classification' => false, 'can_classify' => true],
        'operations' => ['apply', 'move', 'release', 'refund', 'void'],
        'choices' => $choices,
        'history' => $history,
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(!str_contains($linkedAdvanceHtml, 'data-rl-form="classify"'), "Hides reclassify form once link history exists ($locale)");

    $classifyPreviewHtml = renderReceiptLink([
        'can_edit' => true,
        'writes_enabled' => true,
        'review' => [
            'input' => ['key' => str_repeat('f', 32), 'operation' => 'classify', 'classification' => 'patient_advance'],
            'preview' => [
                'identity' => ['P-100', 'Mona', 'Khaled'],
                'operation' => 'classify',
                'classification' => 'patient_advance',
                'previous_classification' => 'separate_income',
                'amount' => '200.00',
                'unit' => 'ILS',
                'number' => 'PAY-42',
                'receipt_date' => '2026-12-20',
                'effective_date' => '2026-12-22',
                'changes' => [],
                'available' => '200.00',
                'reason' => 'Verified patient advance',
            ],
        ],
        'history' => [],
    ], $baseRecord);
    assertOk(str_contains($classifyPreviewHtml, lang('ReceiptLink.confirm_classify')), "Classify preview renders confirm button ($locale)");
    assertOk(str_contains($classifyPreviewHtml, lang('ReceiptLink.previousClassification')), "Classify preview shows previous classification ($locale)");
    assertOk(str_contains($classifyPreviewHtml, lang('ReceiptLink.noCashChanges')), "Classify preview states no cash changes ($locale)");
    assertOk(!str_contains($classifyPreviewHtml, 'ReceiptLink.'), "No leaked keys in classify preview ($locale)");
    $checks++;
}

// 20. R7 multi-source refundable balance presentation (EN & AR): no selection, each invoice selected, free=0 multi-invoice, single source
$splitHistory = [
    ['id' => 1, 'operation' => 'apply', 'business_date' => '2026-12-21', 'amount_base' => '100.00', 'currency' => 'ILS', 'invoice_id' => 101, 'invoice_number' => 'INV-101', 'receipt_id' => 42, 'receipt_number' => 'PAY-42', 'reason' => 'Split A'],
    ['id' => 2, 'operation' => 'apply', 'business_date' => '2026-12-21', 'amount_base' => '50.00', 'currency' => 'ILS', 'invoice_id' => 102, 'invoice_number' => 'INV-102', 'receipt_id' => 42, 'receipt_number' => 'PAY-42', 'reason' => 'Split B'],
];
$extractHelp = static function (string $html): string {
    $part = explode('id="rl-refund-amount-help"', $html)[1] ?? '';
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(explode('</small>', $part)[0] ? substr($part, strpos($part, '>') + 1, strpos($part, '</small>') - strpos($part, '>') - 1) : ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
};
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;

    // 20a. Exact R7 reproducer: 50 free + 100 INV-101 + 50 INV-102 = 200 total across sources
    $r7BasePanel = [
        'funds' => [
            'free' => 5000, 'recorded_free' => 5000,
            'linked' => [101 => 10000, 102 => 5000],
            'refunded' => 0, 'net' => 20000,
            'refundable' => 5000, 'refundable_with_release' => 20000,
            'void' => false,
        ],
        'total' => 20000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['apply', 'move', 'release', 'refund', 'void'],
        'choices' => $choices, 'history' => $splitHistory,
        'clinic_today' => '2026-12-22',
    ];
    $r7NoSelHtml = renderReceiptLink($r7BasePanel, $baseRecord);
    assertOk(str_contains($r7NoSelHtml, esc(lang('ReceiptLink.refundableTotalAcrossSources'))), "R7 labels combined total as across sources ($locale)");
    assertOk(!str_contains($r7NoSelHtml, esc(lang('ReceiptLink.refundableWithRelease'))), "R7 does not use single-invoice label for multiple sources ($locale)");
    assertOk(str_contains($r7NoSelHtml, esc(lang('ReceiptLink.refundMultiSourceHint'))), "R7 summary explains single-source rule and releasing first ($locale)");
    assertOk(str_contains($r7NoSelHtml, 'aria-describedby="rl-refund-amount-help"'), "R7 amount input stays associated with help ($locale)");
    assertOk(str_contains($r7NoSelHtml, 'aria-live="polite"'), "R7 refund help announces dynamic source limit changes ($locale)");
    assertOk(str_contains($r7NoSelHtml, 'data-rl-refundable-cents="5000"') && str_contains($r7NoSelHtml, 'data-rl-refundable-with-release-cents="20000"'), "R7 preserves server data caps ($locale)");
    $noSelHelp = $extractHelp($r7NoSelHtml);
    assertOk(str_contains($noSelHelp, '50.00 ILS') && !str_contains($noSelHelp, '200.00 ILS'), "R7 initial help shows 50.00 ILS unassigned limit, not 200.00 ILS ($locale)");
    assertOk(str_contains($noSelHelp, str_replace('{amount}', '50.00 ILS', lang('ReceiptLink.refundUnassignedLimitHelp'))), "R7 initial help matches localized unassigned template ($locale)");
    $r7VisibleHtml = preg_replace('#<script\b[^>]*>.*?</script>#s', '', $r7NoSelHtml) ?? $r7NoSelHtml;
    assertOk(!str_contains($r7VisibleHtml, '{amount}') && !str_contains($r7VisibleHtml, 'ReceiptLink.'), "R7 no unsubstituted placeholders or leaked keys in rendered HTML ($locale)");
    $cfgJson = explode('</script>', explode('id="receipt-link-config">', $r7NoSelHtml)[1] ?? '')[0];
    $cfg = json_decode($cfgJson, true, 512, JSON_THROW_ON_ERROR);
    foreach (['refundUnassignedLimitHelp', 'refundChooseSourceHelp', 'refundSelectedInvoiceLimitHelp'] as $jsKey) {
        assertOk(($cfg['labels'][$jsKey] ?? '') === lang('ReceiptLink.' . $jsKey), "R7 passes $jsKey to JS config ($locale)");
    }

    // 20b. SSR with draft pre-selecting INV-101 (100.00 ILS) and INV-102 (50.00 ILS)
    foreach ([101 => '100.00 ILS', 102 => '50.00 ILS'] as $invId => $expectedLimit) {
        $selPanel = $r7BasePanel;
        $selPanel['draft'] = ['operation' => 'refund', 'from' => (string) $invId, 'amount' => '10.00'];
        $selHtml = renderReceiptLink($selPanel, $baseRecord);
        $selHelp = $extractHelp($selHtml);
        assertOk(str_contains($selHelp, $expectedLimit) && !str_contains($selHelp, '200.00 ILS'), "R7 SSR draft INV-$invId shows $expectedLimit, not 200.00 ILS ($locale)");
        assertOk(str_contains($selHelp, str_replace('{amount}', $expectedLimit, lang('ReceiptLink.refundSelectedInvoiceLimitHelp'))), "R7 SSR draft INV-$invId matches localized selected-invoice template ($locale)");
    }

    // 20c. Fully allocated across 2 invoices (free=0, INV-101=100, INV-102=50): initial help hides combined 150.00 ILS
    $zeroFreeMultiHtml = renderReceiptLink([
        'funds' => [
            'free' => 0, 'recorded_free' => 0,
            'linked' => [101 => 10000, 102 => 5000],
            'refunded' => 0, 'net' => 15000,
            'refundable' => 0, 'refundable_with_release' => 15000,
            'void' => false,
        ],
        'total' => 15000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['move', 'release', 'refund', 'void'],
        'choices' => $choices, 'history' => $splitHistory,
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(str_contains($zeroFreeMultiHtml, esc(lang('ReceiptLink.refundableTotalAcrossSources'))), "Zero-free multi-invoice labels total across sources ($locale)");
    assertOk(str_contains($zeroFreeMultiHtml, esc(lang('ReceiptLink.refundMultiSourceHint'))), "Zero-free multi-invoice explains release first ($locale)");
    assertOk(str_contains($zeroFreeMultiHtml, 'name="from" required'), "Zero-free multi-invoice keeps from required ($locale)");
    $zeroFreeHelp = $extractHelp($zeroFreeMultiHtml);
    assertOk(!str_contains($zeroFreeHelp, '150.00 ILS'), "Zero-free multi-invoice initial help hides combined 150.00 ILS ($locale)");
    assertOk($zeroFreeHelp === lang('ReceiptLink.refundChooseSourceHelp'), "Zero-free multi-invoice prompts selecting one invoice first ($locale)");

    // 20d. Single unassigned source (free=200, no linked invoices) keeps simple summary and help
    $singleFreeHtml = renderReceiptLink([
        'funds' => [
            'free' => 20000, 'recorded_free' => 20000, 'linked' => [],
            'refunded' => 0, 'net' => 20000,
            'refundable' => 20000, 'refundable_with_release' => 20000,
            'void' => false,
        ],
        'total' => 20000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['apply', 'refund', 'void'],
        'choices' => $choices, 'history' => [],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(!str_contains($singleFreeHtml, esc(lang('ReceiptLink.refundableTotalAcrossSources'))), "Single free source hides combined total row ($locale)");
    assertOk(!str_contains($singleFreeHtml, esc(lang('ReceiptLink.refundMultiSourceHint'))), "Single free source hides multi-source hint ($locale)");
    assertOk(str_contains($extractHelp($singleFreeHtml), '200.00 ILS'), "Single free source keeps 200.00 ILS help ($locale)");
    $checks++;
}

// 21. R12 ineligible destination choices (EN & AR): disabled option with reason, pager kept when all ineligible, draft cleared
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;

    // 21a. Mixed page: 1 eligible + 1 payout-linked + 1 correction-linked
    $mixedChoices = [
        'rows' => [
            ['id' => 101, 'number' => 'INV-101', 'date' => '2026-12-10', 'due' => '150.00', 'eligible' => true, 'ineligible_reason' => null],
            ['id' => 102, 'number' => 'INV-102', 'date' => '2026-12-12', 'due' => '200.00', 'eligible' => false, 'ineligible_reason' => 'destHasProviderPayout'],
            ['id' => 103, 'number' => 'INV-103', 'date' => '2026-12-13', 'due' => '90.00', 'eligible' => false, 'ineligible_reason' => 'destHasInvoiceCorrection'],
        ],
        'page' => 1, 'pages' => 2, 'count' => 120, 'total' => '440.00',
        'uncertain' => false, 'incompatible' => false,
    ];
    $mixedHtml = renderReceiptLink([
        'funds' => ['free' => 20000, 'linked' => [104 => 5000], 'refunded' => 0, 'void' => false],
        'total' => 25000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['apply', 'move', 'release', 'void'],
        'choices' => $mixedChoices,
        'history' => [
            ['id' => 1, 'operation' => 'apply', 'business_date' => '2026-12-21', 'amount_base' => '50.00', 'currency' => 'ILS', 'invoice_id' => 104, 'invoice_number' => 'INV-104', 'receipt_id' => 42, 'receipt_number' => 'PAY-42', 'reason' => 'A'],
        ],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(str_contains($mixedHtml, 'data-rl-ineligible="1"'), "Marks ineligible option with data-rl-ineligible ($locale)");
    assertOk(str_contains($mixedHtml, 'disabled data-rl-ineligible="1"'), "Disables ineligible option ($locale)");
    assertOk(str_contains($mixedHtml, esc(lang('ReceiptLink.destHasProviderPayout'))), "Shows provider payout reason ($locale)");
    assertOk(str_contains($mixedHtml, esc(lang('ReceiptLink.destHasInvoiceCorrection'))), "Shows correction reason ($locale)");
    assertOk(str_contains($mixedHtml, esc(lang('ReceiptLink.destSomeUnavailable', ['count' => 2]))), "Shows restricted count notice ($locale)");
    assertOk(str_contains($mixedHtml, 'data-rl-op="apply"') && str_contains($mixedHtml, 'data-rl-op="move"'), "Keeps Apply/Move available when eligible choice exists ($locale)");
    assertOk(!str_contains($mixedHtml, 'name="second"'), "Hides split when only 1 eligible invoice remains ($locale)");
    assertOk(!str_contains($mixedHtml, 'ReceiptLink.'), "No leaked R12 keys ($locale)");

    // 21b. Page with ONLY payout-linked invoices across multiple pages: hides Apply/Move, keeps notice + pager
    $allBadChoices = [
        'rows' => [
            ['id' => 201, 'number' => 'INV-201', 'date' => '2026-12-10', 'due' => '150.00', 'eligible' => false, 'ineligible_reason' => 'destHasProviderPayout'],
        ],
        'page' => 1, 'pages' => 2, 'count' => 101, 'total' => '150.00',
        'uncertain' => false, 'incompatible' => false,
    ];
    $allBadHtml = renderReceiptLink([
        'funds' => ['free' => 20000, 'linked' => [104 => 5000], 'refunded' => 0, 'void' => false],
        'total' => 25000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['apply', 'move', 'release', 'void'],
        'choices' => $allBadChoices,
        'history' => $history,
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(!str_contains($allBadHtml, 'data-rl-op="apply"'), "Omits Apply when no invoice on page is eligible ($locale)");
    assertOk(!str_contains($allBadHtml, 'data-rl-op="move"'), "Omits Move when no invoice on page is eligible ($locale)");
    assertOk(str_contains($allBadHtml, esc(lang('ReceiptLink.destPageUnavailable'))), "Explains page has no eligible destinations ($locale)");
    assertOk(str_contains($allBadHtml, esc(lang('ReceiptLink.destHasProviderPayout'))), "Shows specific restricted reason even when no select renders ($locale)");
    assertOk(str_contains($allBadHtml, 'data-rl-pager-link'), "Keeps pager visible to reach page 2 ($locale)");

    // 21e. Missing eligibility annotation MUST fail closed (never silently selectable).
    $missingEligibleChoices = [
        'rows' => [
            ['id' => 301, 'number' => 'INV-301', 'date' => '2026-12-10', 'due' => '150.00'],
        ],
        'page' => 1, 'pages' => 1, 'count' => 1, 'total' => '150.00',
        'uncertain' => false, 'incompatible' => false,
    ];
    $missingEligibleHtml = renderReceiptLink([
        'funds' => ['free' => 20000, 'linked' => [], 'refunded' => 0, 'void' => false],
        'total' => 20000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['apply', 'void'],
        'choices' => $missingEligibleChoices,
        'history' => [],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(!str_contains($missingEligibleHtml, 'data-rl-op="apply"'), "Missing eligibility annotation never opens Apply ($locale)");
    assertOk(str_contains($missingEligibleHtml, esc(lang('ReceiptLink.destRestricted'))), "Missing eligibility annotation explains destRestricted ($locale)");

    // 21c. Single open invoice on page, ineligible -> must NOT auto-select or open Apply
    $singleBadHtml = renderReceiptLink([
        'funds' => ['free' => 20000, 'linked' => [], 'refunded' => 0, 'void' => false],
        'total' => 20000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['apply', 'void'],
        'choices' => ['rows' => $allBadChoices['rows'], 'page' => 1, 'pages' => 1, 'count' => 1, 'total' => '150.00', 'uncertain' => false, 'incompatible' => false],
        'history' => [],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(!str_contains($singleBadHtml, 'data-rl-op="apply"'), "Single ineligible invoice never opens Apply ($locale)");

    // 21d. Draft pointing to a now-ineligible invoice (e.g., payout created after preview) clears selection and warns
    $draftBadHtml = renderReceiptLink([
        'funds' => ['free' => 20000, 'linked' => [], 'refunded' => 0, 'void' => false],
        'total' => 20000, 'unit' => 'ILS',
        'can_edit' => true, 'writes_enabled' => true,
        'operations' => ['apply', 'void'],
        'choices' => $mixedChoices,
        'draft' => ['operation' => 'apply', 'target' => '102', 'amount' => '50.00'],
        'history' => [],
        'clinic_today' => '2026-12-22',
    ], $baseRecord);
    assertOk(str_contains($draftBadHtml, esc(lang('ReceiptLink.destDraftIneligible'))), "Warns when draft target became ineligible ($locale)");
    assertOk(!str_contains($draftBadHtml, 'value="102" dir="ltr" data-due="200.00" data-due-cents="20000" disabled data-rl-ineligible="1" data-rl-ineligible-reason="' . esc(lang('ReceiptLink.destHasProviderPayout'), 'attr') . '" selected'), "Never leaves ineligible draft target selected ($locale)");
    $checks++;
}

// A confirmed void is a permanent history entry. It does not tell us why it was voided or whether it was replaced.
foreach (['en', 'ar'] as $locale) {
    $GLOBALS['rl_locale'] = $locale;
    $voided = [
        'writes_enabled' => true, 'can_edit' => true, 'can_find_patient' => true, 'can_create_payment' => true,
        'classification' => ['status' => 'voided', 'reason_code' => 'already_voided'],
        'history' => [['operation' => 'void', 'invoice_id' => null, 'amount_base' => '200.00'] + $history[0]],
        'funds' => ['free' => 0, 'linked' => [], 'refunded' => 0, 'void' => true],
        'total' => 20000, 'unit' => 'ILS', 'void' => true,
    ];
    $body = renderReceiptLink($voided, $baseRecord);
    assertOk(!str_contains($body, lang('ReceiptLink.noEligibleActions')), "Verified void has a next step ($locale)");
    foreach (['voidDuplicate', 'voidDetails', 'voidPatient', 'voidRecordOnce', 'findPatient', 'recordVerifiedPayment'] as $label) {
        assertOk(str_contains($body, esc(lang('ReceiptLink.' . $label))), "Verified void guidance $label ($locale)");
    }
    assertOk(!str_contains($body, 'ReceiptLink.') && !str_contains($body, '<form'), "No untranslated labels or automatic replacement ($locale)");
    $start = workflow_context_url('finance/create?transaction_type=payment', 'finance/42');
    assertOk(str_contains($body, 'href="' . esc($start) . '"'), "New payment does not inherit patient or financial details ($locale)");
    $ledger = 'tab=finances&ledger_sort=2&ledger_dir=asc&history_ref=' . str_repeat('a', 32)
        . '&ledger_page=2&ledger_draft=' . str_repeat('b', 32);
    $origin = 'patient/17?' . $ledger;
    $renderFrom = static fn(string $target): string => renderReceiptLink(
        ['return_to' => $target] + $voided, ['patient_id' => 17] + $baseRecord
    );
    foreach (['tab=finances', $ledger, str_replace(str_repeat('b', 32), 'clear', $ledger)] as $query) {
        $url = workflow_context_url('finance/create?transaction_type=payment', 'finance/42?' . $query);
        assertOk(str_contains($renderFrom('patient/17?' . $query), 'href="' . esc($url) . '"'),
            "Verified payment keeps only the original receipt and flat ledger context ($locale)");
    }
    foreach (['patient/18?' . $ledger, 'patient/17?tab=timeline', 'finance/7?' . $ledger,
        $origin . '&q=private', $origin . '&return_to=finance', 'patient/17?tab=finances&ledger_draft=raw'] as $invalid) {
        assertOk(str_contains($renderFrom($invalid), 'href="' . esc($start) . '"'),
            "Unrelated or invalid origins cannot enter the replacement form ($locale)");
    }
    $checks++;
    assertOk(str_contains($body, 'href="' . site_url('patient') . '"'), "Patient search is independent of the original patient ($locale)");
    foreach ([['can_edit' => false], ['writes_enabled' => false], ['can_find_patient' => false],
        ['classification' => []], ['restricted' => true], ['history' => []]] as $override) {
        $denied = renderReceiptLink($override + $voided, $baseRecord);
        assertOk(!str_contains($denied, 'finance/create') && !str_contains($denied, 'href="' . site_url('patient') . '"'),
            "Unavailable or unverified void has no handoff ($locale)");
    }
    $noCreation = renderReceiptLink(['can_create_payment' => false] + $voided, $baseRecord);
    assertOk(!str_contains($noCreation, 'finance/create') && str_contains($noCreation, esc(lang('ReceiptLink.voidHandoff'))),
        "Editor without create hands off the verified payment ($locale)");
    $checks++;
}

echo "ReceiptLinkView passed {$checks} checks\n";
