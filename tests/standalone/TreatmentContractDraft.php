<?php
// php -n tests/standalone/TreatmentContractDraft.php. Pure draft data, no application boot.
declare(strict_types=1);
use App\Services\TreatmentContractDraft as Draft;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../../app/Services/ChartEvidence.php';
require __DIR__ . '/../../app/Services/TreatmentContractDraft.php';

$total = 0;
function check(bool $ok): void
{
    global $total;
    ++$total;
    if (!$ok) throw new RuntimeException('Draft preservation check ' . $total);
}
function rejects(callable $case): void
{
    try {
        $case();
        check(false);
    } catch (DomainException) {
        check(true);
    }
}
foreach ([true, false] as $edit) {
    rejects(fn() => Draft::requireComplete(['items'=>[['id'=>'1']]], $edit));
    rejects(fn() => Draft::requireComplete(['draft_complete'=>['1']], $edit));
    Draft::requireComplete(['draft_complete'=>'1'], $edit);
}
foreach (['odontogram_json', 'odontogram_svg'] as $field) {
    rejects(fn() => Draft::requireComplete(['draft_complete'=>'1', $field=>'[]'], true));
}
$fields = ['cost_details'=>"  First line\nSecond & <third>  ", 'notes'=>'old', 'duration_plan'=>'0', 'payment_terms'=>null];
check(Draft::terms(['notes'=>'new'], $fields) === ['notes'=>'new']);
check(Draft::terms(['cost_details'=>"  First line\r\nSecond & <third>  ", 'payment_terms'=>''], $fields) === []);
check(Draft::terms(['cost_details'=>'0', 'notes'=>'0', 'duration_plan'=>'0'], $fields) === ['notes'=>'0', 'cost_details'=>'0']);
check(Draft::terms(['cost_details'=>''], $fields) === ['cost_details'=>null]);
rejects(fn() => Draft::terms(['cost_details'=>[]], $fields));

$stored = $fields + ['currency'=>'JOD', 'total_cost'=>'71.80'];
check(Draft::fields(['notes'=>'new'], 'ILS', $stored) === ['notes'=>'new']);
check(Draft::fields(['total_cost'=>'71.8', 'currency'=>'JOD'], 'ILS', $stored) === []);
check(Draft::fields(['currency'=>'EUR', 'total_cost'=>'0'], 'ILS', $stored) === ['currency'=>'EUR', 'total_cost'=>0.0]);
check(Draft::fields(['items'=>[['price'=>'35.90', 'qty'=>2]]], 'ILS') === ['currency'=>'ILS', 'total_cost'=>71.8]);
check(Draft::fields(['currency'=>'CUSTOM'], 'CUSTOM') === ['currency'=>'CUSTOM', 'total_cost'=>0.0]);
foreach ([['currency'=>'other'], ['currency'=>['ILS']], ['total_cost'=>'not money'], ['total_cost'=>'-1'], ['total_cost'=>'1e20'], ['total_cost'=>'12.345']] as $input) {
    rejects(fn() => Draft::fields($input, 'JOD', $stored));
}

$line = ['id'=>33, 'qty'=>'2', 'price'=>'35.90', 'procedure_code'=>null, 'tooth_no'=>'9', 'description'=>"old\nnote"];
$savedLines = [$line, ['id'=>34] + $line];
$a = ['id'=>'33', 'qty'=>'2', 'price'=>'35.9', 'code'=>'', 'tooth'=>'9', 'description'=>"old\r\nnote"];
$b = ['id'=>'34'] + $a;
$zeroLine = ['qty'=>'0'] + $a;
$oldLine = [['qty'=>0] + $line];
$noWrite = ['writes'=>[], 'remove'=>[]];
check(Draft::lines(['items'=>[$zeroLine]], $oldLine, true) === $noWrite);
check(Draft::lines(['items'=>[['qty'=>'2.0'] + $a]], [$line], true) === $noWrite);
check(Draft::lines(['items'=>[['qty'=>'1.0'] + $a]], $oldLine, true)['writes'] === [[33, ['qty'=>1]]]);
rejects(fn() => Draft::lines(['items'=>[$zeroLine]], [$line], true));
check(Draft::lines(['items'=>[$b, $a]], $savedLines, true) === ['writes'=>[], 'remove'=>[]]);
check(Draft::lines(['items'=>[['description'=>'0'] + $a], 'removed_item_ids'=>['34']], $savedLines, true)
    === ['writes'=>[[33, ['description'=>'0']]], 'remove'=>[34]]);
check(Draft::lines(['items'=>[['description'=>'0', 'price'=>'0']]])['writes'][0][1]['description'] === '0');
foreach ([[], ['items'=>[$a]], ['items'=>[$a,$a]], ['items'=>[$a, $b], 'removed_item_ids'=>[34]],
        ['removed_item_ids'=>[33,35]], ['removed_item_ids'=>[33,33]], ['items'=>[$a, '']],
        ['items'=>[$a, ['id'=>'034'] + $b]], ['items'=>[$a, array_diff_key($b, ['description'=>true])]]] as $bad) {
    rejects(fn() => Draft::lines($bad, $savedLines, true));
}
foreach ([['price'=>'-1'], ['qty'=>'1.25'], ['price'=>'1.102'], ['qty'=>'0'], ['code'=>[]], ['id'=>'17'], ['id'=>[]],
        ['price'=>'100000000'], ['qty'=>'2147483648']] as $bad) {
    rejects(fn() => Draft::lines(['items'=>[$bad]]));
}

rejects(fn() => Draft::fields(['total_cost'=>'12.345'], 'ILS'));
check(Draft::fields(['duration_plan'=>"Week 1\r\nWeek 2", 'cost_details'=>"\r\nFirst"], 'ILS',
    ['duration_plan'=>"Week 1\nWeek 2", 'cost_details'=>"\nFirst"]) === []);

$first = ['tooth_number'=>'9', 'condition_type'=>'filling', 'condition_description'=>'تجربة', 'treatment_notes'=>null,
    'treatment_status'=>'pending', 'treatment_date'=>'2026-12-03', 'legacy'=>['keep'=>true]];
$second = ['tooth_number'=>11, 'condition_type'=>'other', 'treatment_status'=>'in_progress', 'legacy'=>'retained'];
$frozen = ['data_snapshot_json'=>json_encode([$first, $second]), 'svg_snapshot'=>'legacy-drawing'];
$empty = ['data_snapshot_json'=>'[]'];
check(Draft::chart($empty)['state'] === 'empty');
check(Draft::chart($empty)['rows'] === []);
check(Draft::chart(null)['state'] === 'missing');
check(Draft::chart(['svg_snapshot'=>'legacy-drawing'])['state'] === 'image');
check(Draft::chart($frozen)['state'] === 'saved');
check(!isset(Draft::chart($frozen)['rows'][0]['legacy']));
check(!isset(Draft::chart($frozen)['rows'][0]['treatment_date']));
$patch = ['tooth_number'=>9, 'condition_type'=>'filling', 'condition_description'=>'تجربة',
    'treatment_notes'=>'', 'treatment_status'=>'pending'];
$changed = array_replace($patch, ['condition_type'=>'crown']);
$json = json_encode([$changed]);
foreach ([$empty, $frozen, null, ['data_snapshot_json'=>'bad'], ['svg_snapshot'=>'legacy-drawing']] as $saved) {
    check(Draft::chartChanges($saved, []) === null);
    check(Draft::chartChanges($saved, ['odontogram_json'=>'[]', 'odontogram_svg'=>'']) === null);
}
check(Draft::chartChanges($frozen, ['changed_teeth'=>json_encode([$patch])]) === null);
rejects(fn() => Draft::chartChanges($frozen, ['changed_teeth'=>$json]));
$result = Draft::chartChanges($frozen, ['changed_teeth'=>$json, 'replace_drawing'=>'1']);
check($result['svg_snapshot'] === null);
check(json_decode($result['data_snapshot_json'], true) === [array_replace($first, ['condition_type'=>'crown']), $second]);
check(json_decode(Draft::chartChanges($empty, ['changed_teeth'=>$json])['data_snapshot_json'], true) === [$changed]);
foreach (['[{}]', '{}', 'not-json', '[{"tooth_number":"1","condition_type":"future"}]'] as $bad) {
    check(Draft::chart(['data_snapshot_json'=>$bad])['state'] === 'unreadable');
    rejects(fn() => Draft::chartChanges(['data_snapshot_json'=>$bad], ['changed_teeth'=>$json]));
}
foreach (['{}', 'bad', [], json_encode([$changed, $changed]), json_encode([['condition_type'=>'healthy']]),
    json_encode([['tooth_number'=>33] + $changed]), json_encode([['treatment_status'=>'unmapped'] + $changed])] as $bad) {
    rejects(fn() => Draft::chartChanges($empty, ['changed_teeth'=>$bad]));
}
check(Draft::chartChanges($empty, ['changed_teeth'=>'[]']) === null);
foreach (['legacy', null, ''] as $legacy) {
    $unstable = ['treatment_status'=>$legacy] + $first;
    $record = ['data_snapshot_json'=>json_encode([$unstable])];
    $amend = ['treatment_status'=>$legacy, 'treatment_notes'=>'updated'] + $patch;
    $result = Draft::chartChanges($record, ['changed_teeth'=>json_encode([$amend])]);
    check(json_decode($result['data_snapshot_json'], true) === [array_replace($unstable, ['treatment_notes'=>'updated'])]);
    rejects(fn() => Draft::chartChanges($record, ['changed_teeth'=>json_encode([['treatment_status'=>'new-other']+$amend])]));
}
echo "Treatment plan draft protection passed $total checks.\n";
