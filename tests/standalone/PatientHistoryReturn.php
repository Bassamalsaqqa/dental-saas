<?php
// No application bootstrap, database or session files.
use App\Libraries\PatientHistoryReturn;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../../app/Libraries/PatientHistoryReturn.php';

$session = new class {
    public array $scope = ['user_id'=>8, 'active_clinic_id'=>12];
    public array $temp = ['other_workflow'=>true];
    public function get($name) { return $this->scope[$name] ?? null; }
    public function getTempKeys() { return array_keys($this->temp); }
    public function getTempdata($name) { return $this->temp[$name] ?? null; }
    public function removeTempdata($name) { unset($this->temp[$name]); }
    public function setTempdata($name, $value, $ttl) {
        if ($ttl !== 600) throw new Error('Unexpected expiry');
        $this->temp[$name] = $value;
    }
};
$check = static function (bool $ok, string $name): void {
    if (!$ok) throw new Error($name);
};
$patient = 101;
$ref = '&history_ref=' . str_repeat('c', 32);
foreach (['timeline', 'appointments', 'examinations', 'treatments'] as $tab) {
    $link = "patient/101?tab=$tab";
    $check(PatientHistoryReturn::isDestination($patient, $link . $ref), 'Return to filtered history');
    $check(PatientHistoryReturn::isDestination($patient, $link), 'Return without a reference');
    $alias = str_replace('patient/', 'patients/', $link);
    $check(PatientHistoryReturn::isDestination($patient, $alias . $ref), 'Plural workspace alias');
    $check(!PatientHistoryReturn::isDestination(102, $alias . $ref), 'Different patient on plural alias');
    $check(!PatientHistoryReturn::isDestination(102, $link . $ref), 'Different patient');
    foreach ([$ref . $ref, $ref . '&url=x', substr($ref, 1), substr($ref, 0, -1), $ref . "\n"] as $invalid) {
        $check(!PatientHistoryReturn::isDestination($patient, $link . $invalid), 'Invalid filtered target');
    }
}
$check(!PatientHistoryReturn::isDestination($patient, 'patient/101?tab=finances' . $ref), 'Ledger uses its own context');
$save = static fn(array $query) => PatientHistoryReturn::remember($session, $patient, $query);
$read = static fn($token) => PatientHistoryReturn::restore($session, $patient, $token);
$empty = ['q'=>'', 'start'=>null, 'end'=>null, 'before'=>null, 'tab'=>'examinations'];
$none = ['filter_ref'=>null, 'page_ref'=>null];
$check($save($empty) === $none && count($session->temp) === 1, 'Ordinary visits save nothing');
$cursor = ['event_at'=>'2023-11-14 22:14:11', 'source_rank'=>0, 'source_order'=>0, 'id'=>51];
$filters = ['q'=>'فحص & review', 'start'=>'2023-11-14', 'end'=>'2023-11-15'];
$selection = $filters + ['tab'=>'examinations', 'before'=>$cursor];
$refs = $save($selection + ['return_to'=>'//foreign.invalid', 'notes'=>'not a filter']);
$check($read($refs['filter_ref']) === $filters, 'Resident tabs use only shared filters');
$check($read($refs['page_ref']) === $selection, 'Only validated query fields and continuation');
$check($save($selection) === $refs && count($session->temp) === 3, 'Same selection reuses references');
$check(PatientHistoryReturn::restore($session, 102, $refs['page_ref']) === null, 'Patient isolation');
foreach (['', 'abc', [], $refs['page_ref']."\n", str_repeat('0', 33)] as $token) {
    $check($read($token) === null, 'Invalid reference');
}
$scope = $session->scope;
foreach ([['user_id'=>9], ['active_clinic_id'=>13], ['global_mode'=>true],
    ['is_impersonating'=>true,'impersonated_clinic_id'=>12]] as $changed) {
    $session->scope = $changed + $scope;
    $check($read($refs['page_ref']) === null, 'Other actor, clinic or mode');
}
foreach ([['user_id'=>0], ['active_clinic_id'=>0], ['global_mode'=>true],
    ['is_impersonating'=>true], ['impersonated_clinic_id'=>13]] as $invalid) {
    $session->scope = $invalid + $scope;
    $check($save($selection) === $none, 'Invalid session cannot save state');
}
$session->scope = $scope;
for ($i=50; $i>0; --$i) {
    $selection['before']['id'] = $i;
    $next = $save($selection);
    $check($read($next['filter_ref']) === $filters && $read($next['page_ref']) === $selection, 'Both current references survive eviction');
}
$check(count($session->temp) === 17 && $session->temp['other_workflow'] && $read($refs['page_ref']) === null,
    'Sixteen references maximum, unrelated workflow preserved');
$single = $save(['q'=>'0'] + $empty);
$check($single['page_ref'] === $single['filter_ref'] && $read($single['page_ref']) === ['q'=>'0'], 'Literal zero search');
$page = $save(['before'=>$cursor] + $empty);
$check($page['filter_ref'] === null && $read($page['page_ref']) === ['tab'=>'examinations','before'=>$cursor], 'Cursor without filters');
echo "PASS patient history references, expiry, scope, reuse and capacity\n";
