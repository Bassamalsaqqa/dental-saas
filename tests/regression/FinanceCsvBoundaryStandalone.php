<?php
declare(strict_types=1);

// Reconstruct the released CSV changes independently of the subsequent date correction.
$root = dirname(__DIR__, 2);
$path = 'app/Controllers/Finance.php';
$base = 'cb55959c261c6f7cfdd0a4ff2d50c7d36fdd083d';
$expected = shell_exec('git -C ' . escapeshellarg($root) . " show $base:$path");
if (!is_string($expected) || $expected === '') {
    throw new RuntimeException('Pre-CSV Finance controller unavailable');
}

$edits = [
    'canAccessFinanceReports' => [
        <<<'OLD'
        return $this->planGuard->isFeatureEnabled($clinicId, 'finance_reports.enabled', false)
            || $this->planGuard->isFeatureEnabled($clinicId, 'reports', false);
OLD,
        <<<'NEW'
        // Stored CSV downloads must use the same report entitlement as generation.
        return $this->planGuard->canAccessFinanceReports($clinicId);
NEW,
    ],
    'export' => [
        <<<'OLD'
        $this->requireFinanceReportsFeature($clinic);
        $this->planGuard->assertFeature($clinic, 'exports.enabled');
OLD,
        <<<'NEW'
        if (!$this->planGuard->canExportFinanceCsv($clinic)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
NEW,
    ],
];
foreach ($edits as $method => [$before, $after]) {
    $expected = str_replace($before, $after, $expected, $count);
    if ($count !== 1) {
        throw new RuntimeException("Expected one pre-CSV admission block for $method");
    }
}
$blob = static fn (string $source): string => sha1("blob " . strlen($source) . "\0" . $source);
if ($blob($expected) !== 'fbe35ecbfa9a02df4e633c3fb76665377965aae5') {
    throw new RuntimeException('CSV admission edits differ from the released Finance controller');
}
// Preserve the historical settlement-date commit blob in Git history.
$reviewedSettlementCommit = '3f28274dc802e68e4955116faa34bfee3de6697f';
$reviewedSettlementSource = shell_exec('git -C ' . escapeshellarg($root) . " show $reviewedSettlementCommit:$path");
if (!is_string($reviewedSettlementSource) || $blob($reviewedSettlementSource) !== 'fb6919df4ed80761c6a026368d3598ea25c63080') {
    throw new RuntimeException('Historical settlement-date baseline differs from reviewed blob');
}

// Verify current Finance controller preserves CSV admission, export column contracts, and localized settlement-date semantics.
$current = file_get_contents("$root/$path");
if (!is_string($current) || $current === '') {
    throw new RuntimeException('Current Finance controller unreadable');
}
// Re-review the complete controller diff before moving this pin, including changes outside export methods.
// Keep both historical baselines above and the method-scoped structural assertions below.
$prior = 'f597aa4ade0c4984e4e50ed808154f2abdfffdd4';
$source = shell_exec('git -C ' . escapeshellarg($root) . " show $prior:$path");
if (!is_string($source) || $blob($source) !== '9f446f304e32a983d2a91498a9aace9b2e4e1fc3') {
    throw new RuntimeException('Historical Finance boundary unavailable');
}
$beforeCorrection = '937fcf03ddbc78684945a9f283073c97d7a198ac';
$reviewedCsv = shell_exec('git -C ' . escapeshellarg($root) . " show $beforeCorrection:$path");
if (!is_string($reviewedCsv) || $blob($reviewedCsv) !== 'd49ceec1f6f70ccc58954544db9f51b4a94f8e18') {
    throw new RuntimeException('Historical pre-correction CSV boundary unavailable');
}
// PR 48 reports the effective funding of corrected expenses. Pin the reviewed controller too.
$corrected = shell_exec('git -C ' . escapeshellarg($root) . " show 63f4426330532c7e72818625579e2002ca94e2ec:$path");
if (!is_string($corrected) || $blob($corrected) !== '23dc3877a8fb1a4ace643386bab64b1c5da9deb1') {
    throw new RuntimeException('Reviewed PR 48 settlement boundary unavailable');
}
// This pass changes just one salary confirmation and two transfer failure messages.
$beforeNotices = str_replace(
    ['Finance.salaryExpenseSaved', 'FinanceTransfer.createUnconfirmed'],
    ['Finance.recordBillSaved', 'FinanceTransfer.unavailable'],
    $current,
    $replacements
);
if ($replacements !== 3 || $corrected !== $beforeNotices || $blob($current) !== '747f401de23bfc805f784afec36ec0e3bd0c392d') {
    throw new RuntimeException('Live Finance controller differs from the reviewed CSV and settlement boundary');
}

$extractMethods = static function (string $source): array {
    $tokens = PhpToken::tokenize(str_replace("\r\n", "\n", $source));
    $methods = [];
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        if ($tokens[$i]->id !== T_FUNCTION) {
            continue;
        }
        $name = null;
        $sigEnd = $i;
        while (++$sigEnd < $n && $tokens[$sigEnd]->text !== '{') {
            if ($name === null && $tokens[$sigEnd]->id === T_STRING) {
                $name = $tokens[$sigEnd]->text;
            }
        }
        if ($name === null || $sigEnd >= $n) {
            continue;
        }
        $bodyStart = $sigEnd + 1;
        $depth = 1;
        $j = $sigEnd;
        while (++$j < $n && $depth > 0) {
            $t = $tokens[$j];
            if ($t->text === '{' || in_array($t->id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif ($t->text === '}') {
                $depth--;
            }
        }
        $methods[$name] = implode('', array_map(static fn (PhpToken $t): string => $t->text, array_slice($tokens, $bodyStart, $j - $bodyStart - 1)));
        $i = $j - 1;
    }
    return $methods;
};

$extractCsvCalls = static function (string $methodBody, string $label): array {
    $tokens = PhpToken::tokenize('<?php ' . $methodBody);
    $calls = [];
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        if ($tokens[$i]->id !== T_STRING || $tokens[$i]->text !== 'csvRow') {
            continue;
        }
        $prev = $i - 1;
        while ($prev >= 0 && $tokens[$prev]->isIgnorable()) {
            $prev--;
        }
        if ($prev < 0 || $tokens[$prev]->id !== T_OBJECT_OPERATOR) {
            continue;
        }
        $open = $i + 1;
        while ($open < $n && $tokens[$open]->isIgnorable()) {
            $open++;
        }
        if ($open >= $n || $tokens[$open]->text !== '(') {
            continue;
        }
        $depth = 1;
        $j = $open;
        $args = [];
        $currentArg = '';
        while (++$j < $n && $depth > 0) {
            $text = $tokens[$j]->text;
            if ($text === '(' || $text === '[') {
                $depth++;
                $currentArg .= $text;
            } elseif ($text === ')' || $text === ']') {
                $depth--;
                if ($depth === 0) {
                    if (trim($currentArg) !== '') {
                        $args[] = trim($currentArg);
                    }
                    break;
                }
                $currentArg .= $text;
            } elseif ($text === ',' && $depth === 1) {
                $args[] = trim($currentArg);
                $currentArg = '';
            } else {
                $currentArg .= $text;
            }
        }
        $parseList = static function (string $expr) use ($label): array {
            $trimmed = trim($expr);
            if (!str_starts_with($trimmed, '[') || !str_ends_with($trimmed, ']')) {
                throw new RuntimeException("Expected array literal in csvRow() for $label");
            }
            $inner = substr($trimmed, 1, -1);
            $parts = PhpToken::tokenize('<?php [' . $inner . ']');
            $items = [];
            $item = '';
            $d = 0;
            for ($k = 2, $m = count($parts) - 1; $k < $m; $k++) {
                $tok = $parts[$k];
                if ($tok->text === '(' || $tok->text === '[') {
                    $d++;
                    $item .= $tok->text;
                } elseif ($tok->text === ')' || $tok->text === ']') {
                    $d--;
                    $item .= $tok->text;
                } elseif ($tok->text === ',' && $d === 0) {
                    $val = trim($item);
                    if ($val !== '') {
                        $items[] = preg_replace('/\s+/', ' ', $val);
                    }
                    $item = '';
                } else {
                    $item .= $tok->text;
                }
            }
            $val = trim($item);
            if ($val !== '') {
                $items[] = preg_replace('/\s+/', ' ', $val);
            }
            return $items;
        };
        $calls[] = [
            'cells' => isset($args[0]) ? $parseList($args[0]) : [],
            'numeric' => isset($args[1]) ? $parseList($args[1]) : [],
        ];
    }
    return $calls;
};

$requireMethod = static function (array $methods, string $name): string {
    if (!isset($methods[$name])) {
        throw new RuntimeException("Finance controller missing method $name");
    }
    return $methods[$name];
};
$requireInOrder = static function (string $body, string $label, array $orderedNeedles): void {
    $offset = 0;
    foreach ($orderedNeedles as $step => $needle) {
        $pos = strpos($body, $needle, $offset);
        if ($pos === false) {
            throw new RuntimeException("Finance controller $label missing or out-of-order check: $step");
        }
        $offset = $pos + strlen($needle);
    }
};

$methods = $extractMethods($current);

// 1. Report and export admission gates bound to their exact methods and execution order.
$reportGateBody = $requireMethod($methods, 'canAccessFinanceReports');
if (preg_replace('/\s+/', ' ', trim(preg_replace('#//.*$#m', '', $reportGateBody))) !== 'return $this->planGuard->canAccessFinanceReports($clinicId);') {
    throw new RuntimeException('canAccessFinanceReports must delegate solely to PlanGuard::canAccessFinanceReports');
}
if (str_contains($reportGateBody, 'isFeatureEnabled')) {
    throw new RuntimeException('canAccessFinanceReports must not bypass PlanGuard with legacy isFeatureEnabled checks');
}

$exportBody = $requireMethod($methods, 'export');
$requireInOrder($exportBody, 'export admission gates', [
    'permission_check' => "if (!\$clinic || !\$actor || !\$this->teamEarningsAllowed('export') || !\$this->hasActorPermission('finance', 'export')) {\n            return \$this->response->setStatusCode(403);\n        }",
    'plan_export_gate' => "if (!\$this->planGuard->canExportFinanceCsv(\$clinic)) {\n            throw \\CodeIgniter\\Exceptions\\PageNotFoundException::forPageNotFound();\n        }",
    'reject_get_or_invalid' => "if (\$this->request->getGet() || !\$this->validExport(\$input)) {\n            return \$this->response->setStatusCode(400)->setBody(lang('Finance.exportFailed'));\n        }",
    'store_csv' => '$this->storageService->storeFinanceCsv($chunks, $name, $clinic, $purpose);',
    'persist_denied_catch' => "catch (\\CodeIgniter\\Exceptions\\PageNotFoundException \$denied) {\n            \$claims[\$identity] = 'denied';",
]);

// 2. CSV formula-injection neutralization bound to csvRow.
$csvRowBody = $requireMethod($methods, 'csvRow');
$requireInOrder($csvRowBody, 'csvRow formula guard', [
    'numeric_opt_out' => 'if (is_string($cell) && !(in_array($index, $numeric, true) && is_numeric($cell))',
    'prefix_regex' => "&& preg_match('/^[\\p{Z}\\p{C}\\s]*[=+@-]/u', \$cell)) {",
    'quote_prefix' => '$cells[$index] = "\'" . $cell;',
    'fputcsv' => 'fputcsv($stream, $cells, \',\', \'"\', \'\');',
]);

// 3. Document CSV headers, ordered column mapping, and numeric column indices (rejects swapped mappings).
$docCsvBody = $requireMethod($methods, 'generateCSVContent');
$docCalls = $extractCsvCalls($docCsvBody, 'generateCSVContent');
if (count($docCalls) !== 7) {
    throw new RuntimeException('generateCSVContent csvRow call count changed: expected 7, got ' . count($docCalls));
}
$expectedDocHeaders = [
    "'ID'",
    "'Transaction ID'",
    "'Patient Name'",
    "'Counterparty'",
    "'Transaction Type'",
    "'Expense Category'",
    "'Original Amount'",
    "'Original Currency'",
    "'Exchange Rate'",
    "'Amount (booked base)'",
    "'Payment Method'",
    "'Liquidity Account'",
    "'Payment Status'",
    "'Transaction Date'",
    "'Due Date'",
    "'Paid Date'",
    "'Service Type'",
    "'Description'",
    "'Recorded At'",
    "'Booked Currency'",
];
$expectedDocValues = [
    "\$row['id']",
    "\$row['transaction_id'] ?? \$row['id']",
    "(\$row['first_name'] ?? '') . ' ' . (\$row['last_name'] ?? '')",
    "\$row['counterparty_name'] ?? ''",
    "\$row['transaction_type']",
    "\$row['expense_category'] ?? ''",
    "FinanceWebMoney::amount(\$row['amount_original'] ?? null)",
    "\$row['currency'] ?? 'UNKNOWN'",
    "FinanceWebMoney::rate(\$row['exchange_rate'] ?? null)",
    "FinanceWebMoney::amount(\$amount)",
    "\$row['settlement_method'] ?? \$row['payment_method']",
    "\$row['settlement_account'] ?? \$row['liquidity_account'] ?? ''",
    "\$row['payment_status']",
    "\$row['transaction_date'] ?? ''",
    "\$row['due_date'] ?? ''",
    "\$row['paid_date'] ?? ''",
    "\$row['service_type']",
    "\$row['description']",
    "\$row['created_at']",
    "\\App\\Services\\ProviderCurrencySummary::currency(\$row['booked_currency'] ?? null)",
];
if ($docCalls[5]['cells'] !== $expectedDocHeaders) {
    throw new RuntimeException('Document CSV header mapping drifted or swapped');
}
if ($docCalls[6]['cells'] !== $expectedDocValues) {
    throw new RuntimeException('Document CSV value mapping drifted or swapped');
}
if ($docCalls[6]['numeric'] !== ['6', '8', '9']) {
    throw new RuntimeException('Document CSV numeric column indices must stay [6, 8, 9]');
}

// 4. Ledger CSV settlement-date rule, ordered headers, ordered value mapping, and numeric indices.
$ledgerCsvBody = $requireMethod($methods, 'generateLedgerCSVContent');
$ledgerCalls = $extractCsvCalls($ledgerCsvBody, 'generateLedgerCSVContent');
if (count($ledgerCalls) !== 8) {
    throw new RuntimeException('generateLedgerCSVContent csvRow call count changed: expected 8, got ' . count($ledgerCalls));
}
if ($ledgerCalls[2]['cells'] !== ["'Business Date Rule'", "'Payments, refunds, expenses, invoice settlements, and provider payouts are grouped by settlement date.'"]) {
    throw new RuntimeException('Ledger CSV business date rule drifted');
}
$expectedLedgerHeaders = [
    "'Report Date'",
    "'Recorded At'",
    "'Source'",
    "'Type'",
    "'Reference'",
    "'Patient Name'",
    "'Patient Number'",
    "'Counterparty'",
    "'Payment Method'",
    "'Liquidity Account'",
    "'Payment Status'",
    "'Category'",
    "'Notes'",
    "'Currency'",
    "'Exchange Rate'",
    "'Original Amount'",
    "'Base Amount'",
    "'Signed Base Amount'",
    "'Booked Currency'",
];
$expectedLedgerValues = [
    "\$row['report_date'] ?? ''",
    "\$row['created_at'] ?? ''",
    "\$row['event_source'] ?? ''",
    "\$row['event_type'] ?? ''",
    "\$row['reference'] ?? ''",
    "\$row['patient_label'] ?? ''",
    "\$row['patient_number'] ?? ''",
    "\$row['counterparty'] ?? ''",
    "\$row['payment_method'] ?? ''",
    "\$row['liquidity_account'] ?? ''",
    "\$row['payment_status'] ?? ''",
    "\$row['category'] ?? ''",
    "\$row['notes'] ?? ''",
    "\$row['currency'] ?? ''",
    "FinanceWebMoney::rate(\$row['exchange_rate'] ?? null)",
    "FinanceWebMoney::amount(\$row['amount_original'] ?? null)",
    "FinanceWebMoney::amount(\$row['amount_base'] ?? null)",
    "FinanceWebMoney::amount(\$row['signed_amount_base'] ?? null)",
    "\$row['base_currency'] ?? 'UNKNOWN'",
];
if ($ledgerCalls[6]['cells'] !== $expectedLedgerHeaders) {
    throw new RuntimeException('Ledger CSV header mapping drifted or swapped');
}
if ($ledgerCalls[7]['cells'] !== $expectedLedgerValues) {
    throw new RuntimeException('Ledger CSV value mapping drifted or swapped');
}
if ($ledgerCalls[7]['numeric'] !== ['14', '15', '16', '17']) {
    throw new RuntimeException('Ledger CSV numeric column indices must stay [14, 15, 16, 17]');
}

// 5. Settlement-date validation and localized rejection bound to their exact methods.
$settlementDateBody = $requireMethod($methods, 'settlementDate');
$requireInOrder($settlementDateBody, 'settlementDate', [
    'read_post' => '$value = $this->request->getPost($field);',
    'default_and_strict' => "return \$value === null ? \$this->dbClinicToday((int) session('active_clinic_id')) : (\$this->strictDateOnly(\$value)\n            ?? throw new \\DomainException(lang('Finance.invalidSettlementDate')));",
]);

$normalizeBody = $requireMethod($methods, 'normalizeFinanceSettlementInput');
if (!str_contains($normalizeBody, "'payment_date' => \$input !== null ? \$input['payment_date'] : \$this->settlementDate('payment_date'),")) {
    throw new RuntimeException('normalizeFinanceSettlementInput must preserve caller date or validate via settlementDate');
}

if (trim($requireMethod($methods, 'addProviderPayoutPayment')) !== 'return $this->payProvider($id, false);'
    || trim($requireMethod($methods, 'markProviderPayoutPaid')) !== 'return $this->payProvider($id, true);') {
    throw new RuntimeException('Provider payout endpoints lost their respective payment modes');
}
$requireInOrder($requireMethod($methods, 'payProvider'), 'payProvider', [
    'non_string_date_reject' => "if (\$rawDate !== null && !is_string(\$rawDate)) {\n                    return \$this->settlementRejected('Finance.invalidSettlementDate');\n                }",
    'omitted_date_only' => '$paidDate = $rawDate === null ? $this->dbClinicToday((int)$clinicId) : $this->strictDateOnly($rawDate);',
    'strict_before_legacy' => '$dateValidForWrite = $paidDate !== null;',
    'legacy_date' => '$paidDate = $this->strictDateOnly($parts[1])',
    'reject_invalid' => "return \$this->settlementRejected('Finance.invalidSettlementDate');",
    'call_writer' => '$this->financeMutationService->recordPayout(',
    'write_date_guard' => 'dateValidForWrite: $dateValidForWrite',
    'uncertain_result' => 'return $this->settlementFailure($e,',
]);

$failureBody = $requireMethod($methods, 'settlementFailure');
$requireInOrder($failureBody, 'settlementFailure', [
    'unexpected' => 'if (!$error instanceof \DomainException)',
    'unconfirmed' => 'setStatusCode(503)',
]);
if (!str_contains($failureBody, "foreach (['invalidPaymentAmount', 'invalidDocumentAmount', 'invalidDocumentRate', 'twoDecimalAmount', 'invalidSettlementDate'] as \$candidate)")) {
    throw new RuntimeException('settlementFailure missing localized invalidSettlementDate mapping');
}

foreach (['en', 'ar'] as $locale) {
    $messages = require "$root/app/Language/$locale/Finance.php";
    if (!is_string($messages['invalidSettlementDate'] ?? null) || trim($messages['invalidSettlementDate']) === '') {
        throw new RuntimeException("Missing localized Finance.invalidSettlementDate for $locale");
    }
}
echo "Finance CSV admission, export columns, and settlement date boundaries passed against $base and $reviewedSettlementCommit\n";
