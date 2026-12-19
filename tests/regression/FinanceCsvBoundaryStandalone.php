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
// Pin the whole file after invoice date checks, provider replay handling and localized rejection.
if ($blob(file_get_contents("$root/$path")) !== 'fb6919df4ed80761c6a026368d3598ea25c63080') {
    throw new RuntimeException('Finance controller differs from the reviewed settlement date correction');
}
echo "Finance CSV admission and settlement date boundaries passed against $base\n";
