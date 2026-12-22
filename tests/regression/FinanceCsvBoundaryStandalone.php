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
$requiredSnippets = [
    'canAccessFinanceReports' => 'return $this->planGuard->canAccessFinanceReports($clinicId);',
    'exportAdmission' => "if (!\$this->planGuard->canExportFinanceCsv(\$clinic)) {\n            throw \\CodeIgniter\\Exceptions\\PageNotFoundException::forPageNotFound();\n        }",
    'documentCsvColumns' => "'Recorded At', 'Booked Currency'",
    'documentCsvNumericCols' => '], [6,8,9]);',
    'ledgerCsvBasis' => "yield \$this->csvRow(['Business Date Rule', 'Payments, refunds, expenses, invoice settlements, and provider payouts are grouped by settlement date.']);",
    'ledgerCsvColumns' => "'Signed Base Amount', 'Booked Currency',",
    'ledgerCsvNumericCols' => '], [14,15,16,17]);',
    'settlementDateDefault' => "return \$value === null ? \$this->dbClinicToday((int) session('active_clinic_id')) : (\$this->strictDateOnly(\$value)\n            ?? throw new \\DomainException(lang('Finance.invalidSettlementDate')));",
    'settlementDateNormalize' => "'payment_date' => \$input !== null ? \$input['payment_date'] : \$this->settlementDate('payment_date'),",
    'payoutDateGuard' => 'dateValidForWrite: $rawDate === null || $this->strictDateOnly($rawDate) !== null',
    'localizedSettlementError' => "foreach (['invalidPaymentAmount', 'invalidDocumentAmount', 'invalidDocumentRate', 'twoDecimalAmount', 'invalidSettlementDate'] as \$candidate)",
];
foreach ($requiredSnippets as $label => $needle) {
    if (!str_contains($current, $needle)) {
        throw new RuntimeException("Finance controller missing expected $label contract");
    }
}
foreach (['en', 'ar'] as $locale) {
    $messages = require "$root/app/Language/$locale/Finance.php";
    if (!is_string($messages['invalidSettlementDate'] ?? null) || trim($messages['invalidSettlementDate']) === '') {
        throw new RuntimeException("Missing localized Finance.invalidSettlementDate for $locale");
    }
}
echo "Finance CSV admission, export columns, and settlement date boundaries passed against $base and $reviewedSettlementCommit\n";
