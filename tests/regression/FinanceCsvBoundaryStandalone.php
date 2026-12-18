<?php
declare(strict_types=1);

// Reconstruct only the two reviewed admission edits. Keep the historical Studio guard independent.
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
if (file_get_contents("$root/$path") !== $expected) {
    throw new RuntimeException('Finance controller differs from the two reviewed CSV admission edits');
}
echo "Finance CSV controller boundary passed against $base\n";
