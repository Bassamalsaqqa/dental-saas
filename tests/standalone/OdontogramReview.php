<?php

declare(strict_types=1);

use App\Libraries\RecordChanged;
use App\Services\OdontogramReview;

if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__, 2) . '/app/';
foreach (['Libraries/RecordChanged', 'Libraries/RecordRevision', 'Services/ChartEvidence', 'Services/OdontogramReview'] as $file) {
    require $root . $file . '.php';
}

$checks = 0;
function check(bool $condition, string $why): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($why);
    ++$checks;
}

function reject(callable $action): void
{
    try {
        $action();
    } catch (RecordChanged) {
        check(true, '');
        return;
    }
    throw new RuntimeException('Accepted an invalid or stale review');
}

$row = [
    'clinic_id'=>'8', 'patient_id'=>'20', 'examination_id'=>null, 'tooth_number'=>'9', 'id'=>'3',
    'condition_type'=>'healthy', 'condition_description'=>'0', 'treatment_status'=>null, 'treatment_notes'=>'ملاحظة',
    'updated_at'=>'2026-12-12 10:00:00',
];
$baseline = OdontogramReview::revisions(8, 20, null, [$row]);
$empty = OdontogramReview::revisions(8, 20, null, []);
check(count(array_unique($empty)) === 32, 'Missing teeth need individual reviews');
check(array_keys(array_diff_assoc($empty, $baseline)) === [9], 'Unrelated teeth must remain editable');
check(OdontogramReview::revisions(8, 20, null, [array_reverse($row, true)]) === $baseline, 'Column order');
$single = OdontogramReview::selection('9', $baseline[9], null);
$batch = OdontogramReview::selection(['32','9'], [$baseline[32],$baseline[9]], '2');
OdontogramReview::check($single, $baseline);
OdontogramReview::check($batch, $baseline);
reject(fn() => OdontogramReview::check($batch, $empty));
reject(fn() => OdontogramReview::check([9=>$empty[9]], $baseline));
reject(fn() => OdontogramReview::check([9=>$empty[1]], $empty));
foreach ([[9,20,null],[8,21,null],[8,20,18]] as [$clinic, $patient, $exam]) {
    reject(fn() => OdontogramReview::check([9=>$empty[9]], OdontogramReview::revisions($clinic, $patient, $exam, [])));
}

$inherited = $row + ['inherited_from_baseline'=>true];
$override = ['inherited_from_baseline'=>false,'examination_id'=>'18','id'=>'4'] + $row;
$visit = fn(array $finding) => OdontogramReview::revisions(8, 20, 18, [$finding]);
$source = $visit($inherited);
$changed = $visit($override);
reject(fn() => OdontogramReview::check([9=>$source[9]], $changed));
reject(fn() => OdontogramReview::check([9=>$changed[9]], $source));
reject(fn() => OdontogramReview::check([9=>$source[9]], $visit(['treatment_notes'=>'changed'] + $inherited)));
foreach (['id'=>'5', 'condition_type'=>'cavity', 'condition_description'=>'', 'treatment_status'=>'pending',
          'treatment_notes'=>'', 'treatment_date'=>'2026-12-12'] as $key => $value) {
    reject(fn() => OdontogramReview::check([9=>$changed[9]], $visit([$key=>$value] + $override)));
}
foreach ([null, '', [$baseline[9]], false, $baseline[9].' '] as $bad) {
    reject(fn() => OdontogramReview::check(OdontogramReview::selection('9', $bad, null), $baseline));
}
foreach ([[[], [], '0'], [['9','9'], ['a','b'], '2'], [['9'], ['a'], '2'], [['9','10'], ['a'], '2'],
          [['09'], ['a'], '1'], [['33'], ['a'],'1'], [[1=>'9'], ['a'], '1'], ['9', 'a', '2']] as $invalid) {
    reject(fn() => OdontogramReview::selection(...$invalid));
}
$en = require $root.'Language/en/Odontogram.php';
$ar = require $root.'Language/ar/Odontogram.php';
check(array_keys($en) === array_keys($ar), 'Translation keys differ');
foreach ($ar as $key => $label) {
    check($en[$key] !== '' && preg_match('/\p{Arabic}/u', $label) === 1, 'Missing translation');
}
echo "Odontogram review passed ($checks checks)\n";
