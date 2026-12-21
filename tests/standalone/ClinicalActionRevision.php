<?php
// The revision is an optimistic comparison, never a substitute for route permissions.
use App\Services\ClinicalActionRevision;
use App\Services\ClinicalRecordChanged;

if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__, 2);
require $root.'/app/Services/ClinicalRecordChanged.php';
require $root.'/app/Services/ClinicalActionRevision.php';

$record = [
    'clinic_id'=>'17', 'id'=>35, 'patient_id'=>81, 'updated_at'=>'2026-12-01 08:00:00',
    'status'=>'active', 'notes'=>'0', 'treatment_type'=>'cleaning', 'medication_name'=>'Synthetic 1',
    'appointment_time'=>'09:00:00', 'source_appointment_id'=>null,
];
$procedure = ['id'=>15, 'status'=>'in_progress', 'tooth_numbers'=>'22'];
$count = 0;
foreach (['treatment','appointment','prescription'] as $kind) {
    $linked = $kind === 'treatment' ? $procedure : null;
    $rendered = $record + ['patient_number'=>'PT-81','first_name'=>'نور','creator_first_name'=>'ريم'];
    $revision = ClinicalActionRevision::forRecord($kind, $rendered, $linked);
    if (!preg_match('/^[a-f0-9]{64}$/D', $revision)) throw new Error($kind);
    ClinicalActionRevision::check($revision, $kind, array_reverse($record, true), $linked);
    $reject = static function ($expected, $type, $row, $related) use (&$count): void {
        try {
            ClinicalActionRevision::check($expected, $type, $row, $related);
        } catch (ClinicalRecordChanged) {
            ++$count;
            return;
        }
        throw new Error('A changed or missing revision was accepted');
    };
    foreach (['clinic_id'=>18,'id'=>36,'patient_id'=>82,'updated_at'=>'2026-12-01 08:01:00',
        'notes'=>'', 'status'=>'completed','appointment_time'=>'10:00:00','medication_name'=>'Synthetic 2',
        'source_appointment_id'=>0] as $key=>$changed) {
        $reject($revision, $kind, [$key=>$changed] + $record, $linked);
    }
    $reject($revision, 'other', $record, $linked);
    $reject($revision, $kind, $record, $linked ? null : $procedure);
    $reject($revision, $kind, $record, ['status'=>'completed'] + $procedure);
    foreach ([null, '', false, [$revision], $revision.' '] as $invalid) {
        $reject($invalid, $kind, $record, $linked);
    }
}
$usage = [
    ['id'=>3,'treatment_id'=>36,'items_used'=>'[{"quantity":2}]','total_cost'=>'14.50'],
    ['id'=>7,'treatment_id'=>36,'items_used'=>'[{"quantity":1}]','total_cost'=>'6.00'],
];
$review = ClinicalActionRevision::forRecord('treatment', $record, $procedure, $usage);
ClinicalActionRevision::check($review, 'treatment', $record, $procedure, [$usage[1], array_reverse($usage[0], true)]);
foreach ([[], [$usage[1]], [['total_cost'=>'15.00']+$usage[0],$usage[1]], [...$usage, ['id'=>9]]] as $differentUsage) {
    try {
        ClinicalActionRevision::check($review, 'treatment', $record, $procedure, $differentUsage);
        throw new Error('Usage changes must invalidate the prior treatment review');
    } catch (ClinicalRecordChanged) {
        ++$count;
    }
}
echo "Verified same-second changes, owner, scope, record and procedure revisions ($count rejections)\n";
