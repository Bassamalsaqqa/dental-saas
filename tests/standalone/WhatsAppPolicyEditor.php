<?php
declare(strict_types=1);

use App\Libraries\WhatsAppNavigation as Location;
use App\Services\WhatsAppPolicyEditor as Editor;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__, 2) . '/app/Services/WhatsAppWorkflowService.php';
require dirname(__DIR__, 2) . '/app/Services/WhatsAppPolicyEditor.php';
require dirname(__DIR__, 2) . '/app/Libraries/WhatsAppNavigation.php';

$count = 0;
function check(bool $ok, string $description): void
{
    global $count;
    if (!$ok) throw new RuntimeException($description);
    ++$count;
}

$policy = ['id'=>10, 'clinic_id'=>17, 'suspended'=>0, 'trigger_toggles_json'=>'{"a":1,"b":1,"c":0,"other":"preserve"}',
    'updated_at'=>'2026-12-10 14:23:30', 'quota_history_verified_at'=>'2026-12-01 00:00:00.123456'] + Editor::LIMITS;
$defaults = ['a'=>1, 'b'=>1, 'c'=>1];
$state = Editor::state(17, $policy, $defaults, true, $defaults);
$submit = ['policy_revision'=>$state['revision'], 'suspended'=>'0', 'trigger_toggles'=>array_fill_keys(array_keys($defaults), '0')] + Editor::LIMITS;
$output = Editor::changes($state, $policy, $submit);
check(json_decode($output['trigger_toggles_json'], true) === ['a'=>0, 'b'=>0, 'c'=>0, 'other'=>'preserve'], 'clear every editable switch');
check(!array_key_exists('quota_history_verified_at', $output), 'cannot verify quota through policy');
check($output['per_patient_daily_limit'] === 3, 'per patient visible limit');
foreach ([['suspended'=>1], ['suspended_reason'=>'late'], ['updated_at'=>'2026-12-10 15:52:25'],
    ['id'=>12], ['quota_history_verified_at'=>null], ['trigger_toggles_json'=>'{"a":0}'], ['daily_limit'=>51]] as $change) {
    $fresh = $change + $policy;
    check(Editor::changes(Editor::state(17, $fresh, $defaults, true, $defaults), $fresh, $submit) === null, 'conflict on '.key($change));
}
check(Editor::changes(Editor::state(8, $policy, $defaults, true, $defaults), $policy, $submit) === null, 'different target');
foreach ([['suspended'=>null], ['per_hour_limit'=>0], ['per_patient_daily_limit'=>-1], ['monthly_limit'=>'4294967296'],
    ['daily_limit'=>[3]], ['trigger_toggles'=>['a'=>'0']], ['trigger_toggles'=>null], ['trigger_toggles'=>['a'=>'0','b'=>'0','c'=>'2']],
    ['policy_revision'=>null], ['suspended_reason'=>str_repeat('س', 256)]] as $change) {
    check(Editor::changes($state, $policy, $change + $submit) === null, 'invalid input '.key($change));
}
$locked = Editor::state(17, $policy, $defaults, true, ['b'=>0]);
check(Editor::changes($locked, $policy, $submit) === null, 'global switch changed');
$submit['policy_revision'] = $locked['revision'];
check(Editor::changes($locked, $policy, $submit) === null, 'cannot overwrite locked switch');
unset($submit['trigger_toggles']['b']);
$edited = Editor::changes($locked, $policy, $submit);
check(json_decode($edited['trigger_toggles_json'], true)['b'] === 1, 'locked switch preserved');
$unavailable = Editor::state(17, $policy, $defaults, false, $defaults);
check(Editor::changes($unavailable, $policy, $submit) === null, 'plan changed');
$submit['policy_revision'] = $unavailable['revision'];
unset($submit['trigger_toggles']);
check(!array_key_exists('trigger_toggles_json', Editor::changes($unavailable, $policy, $submit)), 'locked JSON unchanged');
$bad = Editor::state(17, ['trigger_toggles_json'=>'{'], $defaults, false, []);
check(!$bad['readable'] && Editor::changes($bad, [], ['policy_revision'=>$bad['revision']] + $submit) === null, 'malformed JSON');
$paused = ['suspended'=>1, 'suspended_reason'=>'operator pause'] + $policy;
$pauseState = Editor::state(17, $paused, $defaults, true, $defaults);
$resume = ['suspend'=>'0', 'policy_revision'=>$pauseState['revision']];
check(Editor::pauseChange($pauseState, $paused, $resume) === ['suspended'=>0, 'suspended_reason'=>null], 'explicit current resume');
check(Editor::pauseChange($pauseState, $paused, ['suspend'=>0]) === null, 'no blind resume');
$other = ['suspended_reason'=>'other operator'] + $paused;
check(Editor::pauseChange(Editor::state(17, $other, $defaults, true, $defaults), $other, $resume) === null, 'stale resume');
check(Editor::pauseChange($bad, $policy, ['suspend'=>'1', 'suspended_reason'=>'intervene'])['suspended'] === 1, 'pause unreadable policy');
check(Editor::pauseChange($bad, $paused, ['suspend'=>'0', 'policy_revision'=>$bad['revision']]) === null, 'never resume unreadable policy');
check(Editor::pauseChange($pauseState, $paused, ['suspend'=>'1', 'suspended_reason'=>'replace']) === null, 'new pause reason survives stale request');
check(Editor::changes($pauseState, $paused, ['policy_revision'=>$pauseState['revision'], 'suspended'=>'0',
    'trigger_toggles'=>['a'=>'1', 'b'=>'0', 'c'=>'1']] + $submit) === null, 'ordinary edits do not implicitly remove pauses');
foreach ([14=>false, 15=>true, 10080=>true, 10081=>false] as $minutes=>$valid) {
    $input = ['policy_revision'=>$state['revision'], 'trigger_toggles'=>['a'=>'0', 'b'=>'0', 'c'=>'0'],
        'reminder_lead_time_minutes'=>(string) $minutes] + $submit;
    check((Editor::changes($state, $policy, $input) !== null) === $valid, 'effective reminder range');
}
$legacy = ['reminder_lead_time_minutes'=>3] + $policy;
$legacyState = Editor::state(17, $legacy, $defaults, true, $defaults);
$unchanged = Editor::changes($legacyState, $legacy, ['policy_revision'=>$legacyState['revision'], 'reminder_lead_time_minutes'=>'15'] + $input);
check($unchanged !== null && !isset($unchanged['reminder_lead_time_minutes']), 'preserve legacy timing on unrelated edit');
check(Location::origin('https://example.invalid') === [], 'no arbitrary navigation');
$origin = Location::origin('policies', 'Clinic & رقم', '2');
check(str_ends_with(Location::back(17, $origin), '&page=2#policy-17'), 'same list and row');
check(str_contains(Location::clinic(17, $origin), 'from=policies&q=Clinic+%26+'), 'encoded return');
check(Location::back(17, Location::origin('activity')) === 'controlplane/whatsapp?tab=activity&clinic_id=17', 'same operation');
echo "WhatsApp clinic policy passed $count checks\n";
