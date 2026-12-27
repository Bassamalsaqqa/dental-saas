<?php
// Stream once, then match ascending receipt pages without retaining every refund.
use App\Services\StatementRefundEvidence;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../../app/Services/StatementRefundEvidence.php';
require __DIR__.'/../../app/Services/ClinicSchedulingSettings.php';
function check($condition): void { if (!$condition) throw new RuntimeException('Refund evidence mismatch'); }

$row = ['source_entity_type'=>'finance','source_entity_id'=>2, 'id'=>1,
    'paid_date'=>'2026-12-01','transaction_date'=>'2026-12-01','created_at'=>'2026-12-01 10:00:00'];
$scans = 0;
$stream = static function () use ($row, &$scans) {
    $scans++;
    for ($i=0; $i<5; ++$i) yield array_fill(0, 100, $row);
    yield [['source_entity_id'=>205] + $row];
};
$evidence = new StatementRefundEvidence(7, 4, $stream());
$reasons = [];
foreach (array_chunk(range(1,205),100) as $ids) {
    $candidates = array_fill_keys(array_reverse($ids), ['patient_id'=>4]);
    check($evidence->forCandidates(7, $candidates, $reasons) === [4=>[]]);
}
check($scans === 1 && array_keys($reasons) === [2,205]);
try {
    $evidence->forCandidates(7, [206=>['patient_id'=>5]], $reasons);
    throw new RuntimeException('Other patient accepted');
} catch (LogicException) {}

$legacy = ['source_entity_type'=>null, 'source_entity_id'=>null] + $row;
$rows = [
    ['id'=>10] + $legacy,
    ['id'=>2,'paid_date'=>'2026-12-03'] + $legacy,
    ['id'=>3,'transaction_date'=>'2026-12-04'] + $legacy,
    ['id'=>4,'created_at'=>'2026-12-05 09:00:00'] + $legacy,
    ['id'=>5,'paid_date'=>null] + $legacy,
    ['id'=>6,'source_entity_id'=>101] + $legacy,
];
$legacyEvidence = new StatementRefundEvidence(7, 4, array_chunk($rows, 2));
$reasons = [];
$latest = $legacyEvidence->forCandidates(7, [101=>['patient_id'=>4]], $reasons);
check(array_keys($reasons) === [101]);
check(array_column($latest[4], 'id') === [10,2,3,4,5]);
echo "Statement refund evidence passed\n";
