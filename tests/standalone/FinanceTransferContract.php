<?php
// php tests/standalone/FinanceTransferContract.php — pure DB-free contract checks (requires mbstring; no framework, DB, or network).
if (PHP_SAPI !== 'cli') exit(2);

$root = dirname(__DIR__, 2);
define('APPPATH', $root . '/app/');

require_once APPPATH . 'Helpers/navigation_helper.php';
require_once $root . '/app/Libraries/StudioContext.php';
foreach ([
    'FinanceSettlementConflict',
    'FinanceTreasuryService',
    'FinanceWebMoney',
    'InvoiceCorrectionMoney',
    'ClinicSchedulingSettings',
    'FinanceTransferService',
    'ReceiptAllocation',
] as $service) {
    require_once $root . "/app/Services/{$service}.php";
}

$checks = 0;
$ok = static function (bool $cond, string $label) use (&$checks): void {
    $checks++;
    if (!$cond) {
        throw new RuntimeException("FAIL [$checks]: {$label}");
    }
};

// 1. Deterministic single-reversal key & client key validation
$k1 = App\Services\FinanceTransferService::reverseKey(7, 42);
$k2 = App\Services\FinanceTransferService::reverseKey(7, 42);
$kOtherClinic = App\Services\FinanceTransferService::reverseKey(8, 42);
$ok($k1 === $k2 && $k1 !== $kOtherClinic && strlen($k1) <= 191, 'Deterministic clinic-scoped reverseKey fits VARCHAR(191)');
$ck = App\Services\FinanceTransferService::createKey(7, 3, str_repeat('a', 32));
$ok(strlen($ck) <= 191 && str_contains($ck, '.transfer_create.'), 'createKey fits VARCHAR(191)');
$compKey = App\Services\FinanceTransferService::compensatingKey(7, 99);
$ok(strlen($compKey) <= 191 && $compKey !== $k1 && str_contains($compKey, '.transfer_reverse.comp.99'), 'compensatingKey fits VARCHAR(191) and is distinct from reverseKey');
$ok(App\Services\FinanceTransferService::isClientKey(str_repeat('0', 32)), 'Valid 32-hex key accepted');
$ok(!App\Services\FinanceTransferService::isClientKey('ABC'), 'Short/uppercase key rejected');
$ok(!App\Services\FinanceTransferService::isClientKey(str_repeat('A', 32)), 'Uppercase hex key rejected');

// 2. Two-leg compensating symmetry & validation
$orig = ['from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '60.25', 'transfer_type' => 'cash_deposit_to_bank'];
$comp = App\Services\FinanceTransferService::compensatingLeg($orig);
$ok($comp['from_account'] === 'bank' && $comp['to_account'] === 'safe_cash', 'Compensating leg swaps both accounts');
$ok($comp['amount'] === '60.25' && $comp['amount_cents'] === 6025 && $comp['transfer_type'] === 'internal_transfer', 'Compensating leg preserves exact cents');

$treasury = new App\Services\FinanceTreasuryService();
$ledger = [
    ['event_source' => 'liquidity_transfer', 'liquidity_account' => $orig['from_account'], 'signed_amount_base' => -60.25],
    ['event_source' => 'liquidity_transfer', 'liquidity_account' => $orig['to_account'], 'signed_amount_base' => 60.25],
    ['event_source' => 'liquidity_transfer', 'liquidity_account' => $comp['from_account'], 'signed_amount_base' => -60.25],
    ['event_source' => 'liquidity_transfer', 'liquidity_account' => $comp['to_account'], 'signed_amount_base' => 60.25],
];
$closing = $treasury->summarizeClosingBalances($ledger);
$ok($closing === ['safe_cash' => 0.0, 'bank' => 0.0, 'undeposited_checks' => 0.0, 'total_liquid_funds' => 0.0], 'Original + compensating legs net to 0');

foreach ([
    ['from_account' => 'safe_cash', 'to_account' => 'safe_cash', 'amount' => '10.00'],
    ['from_account' => 'invalid', 'to_account' => 'bank', 'amount' => '10.00'],
    ['from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '0.00'],
    ['from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '10.123'],
    ['from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '-5.00'],
] as $bad) {
    $threw = false;
    try {
        App\Services\FinanceTransferService::compensatingLeg($bad);
    } catch (App\Services\FinanceSettlementConflict) {
        $threw = true;
    }
    $ok($threw, 'Invalid original transfer rejected from reversal');
}

// 3. Reason & create input validation
$ok(App\Services\FinanceTransferService::normalizeReason('  Wrong account  ') === 'Wrong account', 'Reason trimmed');
foreach (['', '   ', "line\nbreak", str_repeat('x', 241), 123] as $badReason) {
    $threw = false;
    try {
        App\Services\FinanceTransferService::normalizeReason($badReason);
    } catch (App\Services\FinanceSettlementConflict $e) {
        $threw = $e->reason === 'TRANSFER_REASON_REQUIRED';
    }
    $ok($threw, 'Invalid reason rejected');
}

$validCreate = App\Services\FinanceTransferService::validateCreateInput([
    'from_account' => 'safe_cash', 'to_account' => 'bank',
    'transfer_type' => 'cash_deposit_to_bank', 'amount' => '15.50',
    'transfer_date' => '', 'notes' => '  Cash drop  ',
], '2026-12-22');
$ok($validCreate['transfer_date'] === '2026-12-22' && $validCreate['amount'] === '15.50' && $validCreate['notes'] === 'Cash drop', 'Missing transfer_date defaults to clinic-local today');

// Exercise the write-time comparison and completed replay without a database.
$requireUnit = new ReflectionMethod(App\Services\FinanceTransferService::class, 'requireCreateCurrency');
$replay = new ReflectionMethod(App\Services\FinanceTransferService::class, 'replayCreate');
$expectConflict = static function (string $reason, callable $attempt) use ($ok): void {
    try {
        $attempt();
    } catch (App\Services\FinanceSettlementConflict $e) {
        $ok($e->reason === $reason && $e->httpStatus === 409, $reason);
        return;
    }
    throw new RuntimeException("Expected {$reason}");
};
$requireUnit->invoke(null, 'USD', 'USD');
foreach (['ILS', null, '', ['USD']] as $submitted) {
    $expectConflict('TRANSFER_CURRENCY_CHANGED', fn () => $requireUnit->invoke(null, $submitted, 'USD'));
}
$json = json_encode(['id' => 12, 'booked_currency' => 'ILS'], JSON_THROW_ON_ERROR);
foreach ([true, false] as $legacy) {
    $terms = $legacy ? $validCreate : $validCreate + ['expected_currency' => 'ILS'];
    $row = [
        'completed_at' => '2026-12-22 11:00:00', 'actor_id' => 3, 'operation' => 'transfer_create',
        'input_hash' => hash('sha256', json_encode([3, $terms], JSON_THROW_ON_ERROR)),
        'result_json' => $json, 'terms_hash' => hash('sha256', $json),
    ];
    $saved = $replay->invoke(null, $row, 3, $validCreate, 'ILS');
    $ok($saved === ['id' => 12, 'booked_currency' => 'ILS', 'replayed' => true], 'Replay preserves original booked unit');
    if ($legacy) {
        $ok($replay->invoke(null, $row, 3, $validCreate, null) === $saved, 'Original historical request still replays');
    } else {
        $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, $row, 3, $validCreate, null));
    }
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, $row, 3, $validCreate, 'USD'));
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, $row, 3, $validCreate, ''));
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, $row, 3, $validCreate, ['ILS']));
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, $row, 3, ['amount' => '16.50'] + $validCreate, 'ILS'));
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, ['terms_hash' => ''] + $row, 3, $validCreate, 'ILS'));
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, ['completed_at' => null] + $row, 3, $validCreate, 'ILS'));
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, ['actor_id' => 99] + $row, 3, $validCreate, 'ILS'));
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, ['operation' => 'transfer_reverse'] + $row, 3, $validCreate, 'ILS'));
}
foreach ([json_encode(null), json_encode('bad'), json_encode(['id' => 12, 'booked_currency' => 'ZZZ'])] as $badJson) {
    $badRow = [
        'completed_at' => '2026-12-22 11:00:00', 'actor_id' => 3, 'operation' => 'transfer_create',
        'input_hash' => hash('sha256', json_encode([3, $validCreate], JSON_THROW_ON_ERROR)),
        'result_json' => $badJson, 'terms_hash' => hash('sha256', (string) $badJson),
    ];
    $expectConflict('SETTLEMENT_IDENTITY_CONFLICT', fn () => $replay->invoke(null, $badRow, 3, $validCreate, null));
}

// 4. EN/AR translation parity and UTF-8 cleanliness
$en = require $root . '/app/Language/en/FinanceTransfer.php';
$ar = require $root . '/app/Language/ar/FinanceTransfer.php';
$ok(array_keys($en) === array_keys($ar), 'EN and AR FinanceTransfer keys match exactly');
// Drawer account names match canonical Finance.liquidityAccount.* labels for the same three accounts.
$finEn = require $root . '/app/Language/en/Finance.php';
$finAr = require $root . '/app/Language/ar/Finance.php';
foreach (['safeCash' => 'safe_cash', 'bank' => 'bank', 'undepositedChecks' => 'undeposited_checks'] as $tk => $acc) {
    $ok($en[$tk] === $finEn['liquidityAccount.' . $acc], "EN {$tk} matches Finance.liquidityAccount.{$acc}");
    $ok($ar[$tk] === $finAr['liquidityAccount.' . $acc], "AR {$tk} matches Finance.liquidityAccount.{$acc}");
}
foreach (['en' => $en, 'ar' => $ar] as $loc => $map) {
    foreach ($map as $k => $v) {
        $ok(is_string($v) && $v !== '' && mb_check_encoding($v, 'UTF-8') && !str_contains($v, "\u{FFFD}") && !str_contains($v, '??'),
            "Clean UTF-8 string {$loc}.{$k}");
    }
}

// 5. Generic targets batch interface removed from ReceiptAllocation & Finance controller
$ok(!defined(App\Services\ReceiptAllocation::class . '::MAX_BATCH_TARGETS'), 'MAX_BATCH_TARGETS removed');
$ref = new ReflectionMethod(App\Services\ReceiptAllocation::class, 'parseInputs');
$ref->setAccessible(true);
$targetsRejected = false;
try {
    $ref->invoke(null, 'apply', 10, ['targets' => [['invoice_id' => 11, 'amount' => '5.00']]]);
} catch (App\Services\FinanceSettlementConflict $e) {
    $targetsRejected = $e->reason === 'RECEIPT_UNSUPPORTED_OPERATION';
}
$ok($targetsRejected, 'Generic targets batch array rejected as unsupported');
[$legs] = $ref->invoke(null, 'apply', 10, ['target' => '11', 'amount' => '5.00', 'second' => '12', 'split' => '7.50']);
$ok($legs === [11 => 500, 12 => 750], 'Existing 2-way split apply preserved');
$financeSrc = (string) file_get_contents($root . '/app/Controllers/Finance.php');
$ok(!str_contains($financeSrc, "'targets', 'from'"), 'Finance::handleReceiptLink removed targets from whitelist');
$ok(str_contains($financeSrc, 'canClassifyNow'), 'Finance::buildReceiptPanel allows explicit R1 historical classification');

// 5b. Service source invariants (Huda confirmed FinanceBookedCurrency::transfer, no broad audit lock, rollback before ledger read, integer cents, locked subscription)
$transferSvcSrc = (string) file_get_contents($root . '/app/Services/FinanceTransferService.php');
$ok(substr_count($transferSvcSrc, '->lockClinicAndAuthorize(') === 2, 'Creation and reversal use the shared treasury guard');
$transferSvcSrc .= file_get_contents($root . '/app/Services/TreasuryWriteGuard.php');
$ok(str_contains($transferSvcSrc, "->transfer(\$clinic, 'ft')"), 'FinanceTransferService uses confirmed FinanceBookedCurrency::transfer($clinic, \'ft\')');
$ok(str_contains($transferSvcSrc, 'lockCurrentSubscription($clinic)'), 'FinanceTransferService locks current subscription');
$ok(!str_contains($transferSvcSrc, 'assertSubscriptionActive'), 'FinanceTransferService avoids throwing PageNotFoundException via PlanGuard');
$ok(str_contains($transferSvcSrc, 'TRANSFER_FUTURE_DATE'), 'FinanceTransferService blocks future-dated transfer reversal');
$ok(str_contains($transferSvcSrc, 'TRANSFER_SUBSCRIPTION_INACTIVE'), 'FinanceTransferService returns clean inactive subscription conflict');
$ok(!preg_match('/activity_logs[\s\S]{0,400}FOR UPDATE/', $transferSvcSrc), 'FinanceTransferService never takes broad FOR UPDATE lock on activity_logs');
$ok(!str_contains($transferSvcSrc, "amount_cents'] / 100"), 'FinanceTransferService previewBalances uses integer cents, not float division');
$ok(!str_contains($transferSvcSrc, 'previewBalances') && !str_contains($transferSvcSrc, 'FinanceCashReadService'), 'FinanceTransferService preview returns immutable delta without full ledger read');
$ok(str_contains($transferSvcSrc, "'deltas' => \$deltas") && str_contains($transferSvcSrc, 'OP_COMPENSATION'), 'FinanceTransferService binds immutable deltas and records durable compensating identity');
$ok(str_contains($transferSvcSrc, 'self::compensatingKey($clinic, $originalId)'), 'FinanceTransferService checks durable compensatingKey even without audit row');
$ok(!str_contains($transferSvcSrc, 'JSON_EXTRACT'), 'FinanceTransferService performs zero JSON scans under lock');
$ok(str_contains($transferSvcSrc, 'SELECT id, status FROM clinics WHERE id = ? FOR UPDATE'), 'FinanceTransferService locks and validates clinic status');

// 6. Render transfers.php safely with active/reversed/compensating/finance-linked rows, review panel, drawer gap, and XSS escaping
$GLOBALS['t_locale'] = 'en';
$GLOBALS['t_cats'] = [
    'en' => ['Finance' => require $root . '/app/Language/en/Finance.php', 'FinanceTransfer' => $en, 'Studio' => require $root . '/app/Language/en/Studio.php'],
    'ar' => ['Finance' => require $root . '/app/Language/ar/Finance.php', 'FinanceTransfer' => $ar, 'Studio' => require $root . '/app/Language/ar/Studio.php'],
];
function lang(string $key, array $args = []): string {
    [$group, $name] = explode('.', $key, 2);
    $val = $GLOBALS['t_cats'][$GLOBALS['t_locale']][$group][$name] ?? $key;
    if (!is_string($val)) return $key;
    foreach ($args as $k => $v) $val = str_replace('{' . $k . '}', (string) $v, $val);
    return $val;
}
function helper($name): void {}
function esc($v, $ctx = 'html'): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function base_url($p = ''): string { return '/' . ltrim($p, '/'); }
function asset_version($p): string { return 'test'; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="syn">'; }
function has_permission($m, $a): bool { return true; }
function formatCurrency($a): string { return number_format((float) $a, 2) . ' ILS'; }
$GLOBALS['t_session'] = [];
function session($k = null) { return $k === null ? null : ($GLOBALS['t_session'][$k] ?? null); }
function view($name, $data = []): string {
    if ($name === 'finance/partials/creation_errors') {
        extract($data, EXTR_SKIP);
        ob_start();
        require APPPATH . 'Views/finance/partials/creation_errors.php';
        return (string) ob_get_clean();
    }
    return $name === 'components/studio_context' ? '<input type="hidden" name="rendered_context" value="ctx">' : '';
}
$render = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    $runner = function () use ($vars) {
        extract($vars, EXTR_SKIP);
        ob_start();
        require APPPATH . 'Views/finance/transfers.php';
        return (string) ob_get_clean();
    };
    return $runner->call(new class {
        function extend($x) {}
        function section($x) {}
        function endSection() {}
    });
};

$baseVars = [
    'clinic_today' => '2026-12-22',
    'transfer_request_key' => str_repeat('b', 32),
    'liquidity_account_options' => ['safe_cash' => 'Safe Cash', 'bank' => 'Bank', 'undeposited_checks' => 'Checks'],
    'can_reverse_transfer' => true,
    'can_view_drawer' => true,
    'reporting_currency' => 'ILS',
    'treasury_closing' => ['safe_cash' => 100.0, 'bank' => 250.0, 'undeposited_checks' => 50.0, 'total_liquid_funds' => 400.0],
    'drawer_day' => ['cash' => ['cashIn' => 10000, 'cashOut' => -2000, 'cashTransfers' => -5000, 'cashCorrections' => 0]],
    'drawer_day_limit' => false,
    'reversal_map' => [
        'available' => true,
        'reversed_by' => [1 => ['compensating_id' => 2, 'original_id' => 1, 'date' => '2026-12-22', 'reason' => 'Mistake', 'recorded_at' => '2026-12-22T10:00:00Z']],
        'reverses' => [2 => ['compensating_id' => 2, 'original_id' => 1, 'original_date' => '2026-12-21', 'reason' => 'Mistake', 'recorded_at' => '2026-12-22T10:00:00Z']],
    ],
    'transfers' => [
        ['id' => 1, 'transfer_date' => '2026-12-21', 'transfer_type' => 'cash_deposit_to_bank', 'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '50.00', 'booked_currency' => 'ILS', 'notes' => '<script>alert(1)</script>'],
        ['id' => 2, 'transfer_date' => '2026-12-22', 'transfer_type' => 'internal_transfer', 'from_account' => 'bank', 'to_account' => 'safe_cash', 'amount' => '50.00', 'booked_currency' => 'ILS', 'notes' => 'Reversal of TRF-1: Mistake'],
        ['id' => 3, 'transfer_date' => '2026-12-22', 'transfer_type' => 'internal_transfer', 'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '25.00', 'booked_currency' => 'ILS', 'notes' => 'Linked', 'related_finance_id' => 99],
        ['id' => 4, 'transfer_date' => '2026-12-22', 'transfer_type' => 'cash_deposit_to_bank', 'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '30.00', 'booked_currency' => 'ILS', 'notes' => 'Active'],
    ],
    'transfer_review' => [
        'input' => ['key' => str_repeat('c', 32), 'reason' => 'Wrong drawer <x>'],
        'preview' => [
            'original_transfer_id' => 4, 'original_transfer_date' => '2026-12-22', 'effective_date' => '2026-12-22',
            'original_from_account' => 'safe_cash', 'original_to_account' => 'bank',
            'from_account' => 'bank', 'to_account' => 'safe_cash',
            'amount' => '30.00', 'currency' => 'ILS', 'reason' => 'Wrong drawer <x>',
            'deltas' => ['bank' => '-30.00', 'safe_cash' => '30.00'],
        ],
    ],
];
foreach (['en', 'ar'] as $loc) {
    $GLOBALS['t_locale'] = $loc;
    $GLOBALS['t_session'] = ['success' => 'Saved <ok>', 'error' => 'Error <bad>'];
    $html = $render($baseVars);
    $GLOBALS['t_session'] = [];
    // layouts/studio.php owns session('success'); transfers.php must not duplicate it while keeping session('error').
    $ok(!str_contains($html, 'Saved &lt;ok&gt;') && !str_contains($html, 'form-notice--success'), "No duplicate success banner inside transfers view ({$loc})");
    $ok(str_contains($html, 'class="form-notice form-notice--error" role="alert">Error &lt;bad&gt;</p>'), "Error notice still rendered and escaped ({$loc})");
    // Reversal preview stays neutral (not error red), keeps deltas/confirm/cancel, and uses plain connector text.
    $ok(str_contains($html, '<p class="form-notice" role="status">' . esc(lang('FinanceTransfer.noMoneyChanged')) . '</p>'), "Reversal neutrality notice uses neutral surface ({$loc})");
    $ok(str_contains($html, 'Safe Cash ' . lang('FinanceTransfer.toAccountConnector') . ' Bank')
        && str_contains($html, 'Bank ' . lang('FinanceTransfer.toAccountConnector') . ' Safe Cash')
        && !str_contains($html, ' → '), "Reversal preview uses localized connector instead of bidi-fragile arrow ({$loc})");
    $ok(str_contains($html, '-30.00 ILS') && str_contains($html, '+30.00 ILS') && str_contains($html, 'name="confirm" value="1"'), "Reversal deltas and confirm preserved ({$loc})");
    // Reversal reason keeps its persistent associated label and omits a redundant truncating placeholder.
    $ok(str_contains($html, '<label for="reverse-reason-4">' . esc(lang('FinanceTransfer.reason')) . '</label>')
        && preg_match('/<input\b[^>]*\bid="reverse-reason-4"[^>]*>/', $html, $reasonInput) === 1
        && !str_contains($reasonInput[0], 'placeholder='), "Reversal reason uses persistent label without placeholder ({$loc})");
    // Quick Summary uses plain capitalized count label and avoids database implementation jargon.
    $ok(str_contains($html, '<dt>' . esc(lang('FinanceTransfer.loadedTransfers')) . '</dt>')
        && !str_contains($html, '<dt>events</dt>'), "Quick Summary uses plain loaded-transfers label ({$loc})");
    $allCopy = implode("\n", $loc === 'en' ? $en : $ar);
    foreach (['foreign-key', 'idempotency', 'settlement requests', 'immutable audit', 'settlement schema', 'request key',
              'مفتاح أجنبي', 'طلبات التسوية', 'سجلات التدقيق الثابتة', 'مخطط التسويات', 'مفتاح طلب'] as $jargon) {
        $ok(stripos($allCopy, $jargon) === false && stripos($html, $jargon) === false, "No technical jargon '{$jargon}' ({$loc})");
    }
    $ok(str_contains($html, 'name="expected_currency" value="ILS"')
        && str_contains($html, 'for="transfer-amount">' . esc(lang('Finance.amount')) . ' <bdi dir="ltr">ILS</bdi>'), "Amount displays submitted currency ({$loc})");
    $retryHtml = $render(['reporting_currency' => 'USD', 'financeRetry' => [
        'draft' => ['amount' => '17.25', 'expected_currency' => 'ILS', 'notes' => 'Keep me'],
        'errors' => ['amount' => 'FinanceTransfer.currencyChanged'],
    ]] + $baseVars);
    $ok(str_contains($retryHtml, 'name="expected_currency" value="USD"')
        && !str_contains($retryHtml, 'value="17.25"') && str_contains($retryHtml, 'Keep me')
        && str_contains($retryHtml, lang('FinanceTransfer.currencyChanged'))
        && !str_contains($retryHtml, 'FinanceTransfer.'), "Changed currency requires re-entry ({$loc})");
    $conflictRetryHtml = $render(['reporting_currency' => 'USD', 'financeRetry' => [
        'draft' => ['amount' => '17.25', 'expected_currency' => 'USD', 'notes' => 'Keep conflict'],
        'errors' => ['request_key' => 'FinanceTransfer.conflict'],
    ]] + $baseVars);
    $ok(!str_contains($conflictRetryHtml, 'value="17.25"') && str_contains($conflictRetryHtml, 'Keep conflict')
        && str_contains($conflictRetryHtml, lang('FinanceTransfer.conflict'))
        && str_contains($conflictRetryHtml, lang('FinanceTransfer.currencyChanged'))
        && !str_contains($conflictRetryHtml, 'FinanceTransfer.'), "Request key conflict clears amount and localizes ({$loc})");
    $unavailableRetryHtml = $render(['reporting_currency' => 'ZZZ', 'financeRetry' => [
        'draft' => ['amount' => '17.25', 'expected_currency' => 'ILS', 'notes' => 'Keep draft'],
        'errors' => ['amount' => 'FinanceTransfer.createCurrencyUnavailable'],
    ]] + $baseVars);
    $ok(str_contains($unavailableRetryHtml, lang('FinanceTransfer.createCurrencyUnavailable'))
        && !str_contains($unavailableRetryHtml, lang('FinanceTransfer.currencyChanged'))
        && !str_contains($unavailableRetryHtml, 'value="17.25"') && str_contains($unavailableRetryHtml, 'Keep draft')
        && !str_contains($unavailableRetryHtml, '<bdi dir="ltr"></bdi>')
        && str_contains($unavailableRetryHtml, 'class="button primary" disabled>')
        && !str_contains($unavailableRetryHtml, 'FinanceTransfer.'), "Unavailable currency retry keeps unavailable notice ({$loc})");
    $unavailableConflictHtml = $render(['reporting_currency' => 'ZZZ', 'financeRetry' => [
        'draft' => ['amount' => '17.25', 'expected_currency' => 'ZZZ', 'notes' => 'Keep unavailable conflict'],
        'errors' => ['request_key' => 'FinanceTransfer.conflict'],
    ]] + $baseVars);
    $ok(str_contains($unavailableConflictHtml, lang('FinanceTransfer.conflict'))
        && str_contains($unavailableConflictHtml, lang('FinanceTransfer.createCurrencyUnavailable'))
        && !str_contains($unavailableConflictHtml, lang('FinanceTransfer.currencyChanged'))
        && !str_contains($unavailableConflictHtml, 'value="17.25"')
        && !str_contains($unavailableConflictHtml, 'FinanceTransfer.'), "Unavailable currency conflict never prompts to check missing unit ({$loc})");
    $ok(!str_contains($html, '<script>alert(1)</script>') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), "XSS escaped ({$loc})");
    $ok(!str_contains($html, 'Wrong drawer <x>') && str_contains($html, 'Wrong drawer &lt;x&gt;'), "Review reason escaped ({$loc})");
    $ok(!str_contains($html, 'FinanceTransfer.'), "No leaked FinanceTransfer keys ({$loc})");
    $ok(str_contains($html, 'name="request_key" value="' . str_repeat('b', 32) . '"'), "Hidden request_key emitted ({$loc})");
    $ok(substr_count($html, 'data-reason-choices=') === 1 && str_contains($html, esc($GLOBALS['t_cats'][$loc]['FinanceTransfer']['reasonRequired'])), "Only eligible reversal offers reasons ($loc)");
    $ok(str_contains($html, 'action="/finance/transfers/4/reverse"'), "Eligible active transfer offers reverse ({$loc})");
    $ok(!str_contains($html, 'action="/finance/transfers/1/reverse"'), "Already reversed hides reverse ({$loc})");
    $ok(!str_contains($html, 'action="/finance/transfers/2/reverse"'), "Compensating row hides reverse ({$loc})");
    $ok(!str_contains($html, 'action="/finance/transfers/3/reverse"'), "Finance-linked row hides reverse ({$loc})");
    $ok(str_contains($html, '400.00 ILS') && str_contains($html, '-30.00 ILS') && str_contains($html, '+30.00 ILS'), "Drawer closing and immutable two-leg deltas shown ({$loc})");
    $ok(str_contains($html, '55.00 ILS') && !str_contains($html, '155.00'), "Reversed pair excluded from active transfers total ({$loc})");
    $ok(str_contains($html, $GLOBALS['t_cats'][$loc]['FinanceTransfer']['reversedExcludedNote']), "Reversed excluded note shown ({$loc})");
}

// Legacy cashGap rendering (drawer_day cash === null)
$GLOBALS['t_locale'] = 'en';
$gapHtml = $render(['drawer_day' => ['cash' => null], 'transfer_review' => null] + $baseVars);
$ok(str_contains($gapHtml, $en['cashGap']), 'cashGap notice rendered when drawer cash is null');

// Unknown reporting currency hides unverified unit, drawer figures, active total, and reverse forms
$unknownHtml = $render(['reporting_currency' => 'ZZZ', 'transfer_review' => null] + $baseVars);
$ok(str_contains($unknownHtml, $en['createCurrencyUnavailable']) && str_contains($unknownHtml, 'class="button primary" disabled>'), 'Unknown currency disables new transfers');
$ok(!str_contains($unknownHtml, 'ZZZ') && str_contains($unknownHtml, $en['cashGap']) && !str_contains($unknownHtml, '55.00 ILS') && !str_contains($unknownHtml, 'action="/finance/transfers/4/reverse"'), 'Unknown reporting unit hides unit, drawer cash, total, and reverse actions');

// Drawer access guard is strictly default-off AND hides legacy before/after balances even with preview open
$defaultOffVars = $baseVars;
unset($defaultOffVars['can_view_drawer']);
$defaultOffVars['transfer_review']['preview']['before'] = ['safe_cash' => '100.00', 'bank' => '250.00'];
$defaultOffVars['transfer_review']['preview']['after'] = ['safe_cash' => '130.00', 'bank' => '220.00'];
$defaultOffHtml = $render($defaultOffVars);
$ok(!str_contains($defaultOffHtml, $en['drawerSummary']) && !str_contains($defaultOffHtml, '400.00 ILS') && !str_contains($defaultOffHtml, '130.00 ILS') && !str_contains($defaultOffHtml, '220.00 ILS') && str_contains($defaultOffHtml, '-30.00 ILS'), 'Drawer figures default-off and legacy before/after balances never rendered even with preview open');

// Explicit can_view_drawer=false also hides drawer summary and legacy before/after balances while keeping immutable delta
$noDrawerVars = $baseVars;
$noDrawerVars['can_view_drawer'] = false;
$noDrawerVars['transfer_review']['preview']['before'] = ['safe_cash' => '100.00', 'bank' => '250.00'];
$noDrawerVars['transfer_review']['preview']['after'] = ['safe_cash' => '130.00', 'bank' => '220.00'];
$noDrawerHtml = $render($noDrawerVars);
$ok(!str_contains($noDrawerHtml, $en['drawerSummary']) && !str_contains($noDrawerHtml, '400.00 ILS') && !str_contains($noDrawerHtml, '130.00 ILS') && !str_contains($noDrawerHtml, '220.00 ILS'), 'Drawer figures and legacy preview balances hidden when can_view_drawer is false');

// Mixed/unlike booked_currency (USD 30 alongside ILS 25) suppresses total and disables USD reversal
$mixedVars = $baseVars;
$mixedVars['transfer_review'] = null;
$mixedVars['transfers'][3]['booked_currency'] = 'USD';
$mixedHtml = $render($mixedVars);
$ok(!str_contains($mixedHtml, '55.00 ILS') && str_contains($mixedHtml, $en['mixedUnitsNotice']) && str_contains($mixedHtml, '30.00 USD') && !str_contains($mixedHtml, 'action="/finance/transfers/4/reverse"'), 'USD 30 row never contributes to ILS total and cannot be reversed');

// Missing/unproven per-row booked_currency suppresses total, shows unitUnknown, and disables reversal (no fallback to ILS)
$unprovenVars = $baseVars;
$unprovenVars['transfer_review'] = null;
unset($unprovenVars['transfers'][3]['booked_currency']);
$unprovenHtml = $render($unprovenVars);
$ok(!str_contains($unprovenHtml, '55.00 ILS') && str_contains($unprovenHtml, $en['mixedUnitsNotice']) && str_contains($unprovenHtml, '30.00 ' . $en['unitUnknown']) && !str_contains($unprovenHtml, 'action="/finance/transfers/4/reverse"'), 'Missing per-row booked_currency never falls back to reporting currency');

// Preview with mismatched currency hides delta table and confirm button
$mismatchReviewVars = $baseVars;
$mismatchReviewVars['transfer_review']['preview']['currency'] = 'USD';
$mismatchReviewHtml = $render($mismatchReviewVars);
$ok(!str_contains($mismatchReviewHtml, 'name="confirm" value="1"') && !str_contains($mismatchReviewHtml, '-30.00 USD') && str_contains($mismatchReviewHtml, $en['currencyUnavailable']), 'Mismatched preview currency hides delta and blocks confirm');

// Future-dated transfer row hides reverse form and shows futureDateBlocked
$futureVars = $baseVars;
$futureVars['transfer_review'] = null;
$futureVars['transfers'][] = ['id' => 5, 'transfer_date' => '2026-12-25', 'transfer_type' => 'internal_transfer', 'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '10.00', 'booked_currency' => 'ILS', 'notes' => 'Future'];
$futureHtml = $render($futureVars);
$ok(!str_contains($futureHtml, 'action="/finance/transfers/5/reverse"') && str_contains($futureHtml, $en['futureDateBlocked']), 'Future-dated transfer hides reverse form and displays blocked notice');

// Minimal legacy fixture rendering (no optional keys)
$minimal = $render(['transfers' => [], 'liquidity_account_options' => ['safe_cash' => 'Safe Cash']]);
$ok(substr_count($minimal, 'rendered_context') === 1, 'Minimal transfers view emits studio_context exactly once');

echo "FinanceTransferContract passed {$checks} checks\n";
