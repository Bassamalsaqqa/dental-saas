<?php
// No application bootstrap, database or session files.
use App\Libraries\PatientHistoryReturn;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../../app/Libraries/PatientHistoryReturn.php';

$session = new class {
    public array $scope = ['user_id'=>8, 'active_clinic_id'=>12];
    public array $temp = ['other_workflow'=>true];
    public array $expires = [];
    public int $now = 1000;
    public function get($name) { return $this->scope[$name] ?? null; }
    public function getTempKeys() { return array_keys($this->temp); }
    public function getTempdata($name) {
        if (($this->expires[$name] ?? PHP_INT_MAX) <= $this->now) $this->removeTempdata($name);
        return $this->temp[$name] ?? null;
    }
    public function removeTempdata($name) { unset($this->temp[$name], $this->expires[$name]); }
    public function set($name, $value) { $this->temp[$name] = $value; }
    public function setTempdata($name, $value, $ttl) {
        if ($ttl !== 600) throw new Error('Unexpected expiry');
        $this->expires[$name] = $this->now + $ttl;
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
$ledgerPath = 'patient/101?tab=finances';
$sort = '&ledger_sort=6&ledger_dir=asc';
$draft = '&ledger_draft=' . str_repeat('f', 32);
$check(!PatientHistoryReturn::isDestination($patient, 'patient/101?tab=timeline' . $draft), 'Only finance accepts ledger drafts');
foreach ([$ref, $sort . '&ledger_page=2', $sort . $ref . '&ledger_page=2', $draft, $sort . $ref . '&ledger_page=2' . $draft,
    $sort . $ref . '&ledger_page=2&ledger_draft=clear'] as $context) {
    $check(PatientHistoryReturn::isDestination($patient, $ledgerPath . $context), 'Validated ledger context');
    $check(!PatientHistoryReturn::isDestination(102, $ledgerPath . $context), 'Ledger patient isolation');
}
foreach ([$draft . $draft, $draft . $ref, $draft . '&ledger_page=1', '&ledger_draft=raw', '&ledger_draft=' . str_repeat('F', 32),
    $ref . $ref, $ref . '&q=test', '&ledger_sort=7&ledger_dir=desc', '&ledger_sort=0&ledger_dir=down',
    $sort . '&ledger_page=0', $sort . '&ledger_page=-1', $sort . '&ledger_page=1&return_to=patient/2',
    '&history_ref=raw', '&ledger_dir=asc', '&ledger_page=1&ledger_page=2'] as $invalid) {
    $check(!PatientHistoryReturn::isDestination($patient, $ledgerPath . $invalid), 'Invalid ledger context');
}
$save = static fn(array $query) => PatientHistoryReturn::remember($session, $patient, $query);
$read = static fn($token) => PatientHistoryReturn::restore($session, $patient, $token);
$empty = ['q'=>'', 'start'=>null, 'end'=>null, 'before'=>null, 'tab'=>'examinations'];
$full = clone $session;
$ledgerQuery = ['tab'=>'finances'] + $empty;
$apply = static fn($q) => PatientHistoryReturn::remember($full, $patient, ['q'=>$q] + $ledgerQuery)['filter_ref'];
$oldest = $apply('applied');
$nextOldest = $apply('next oldest');
for ($i=2; $i<16; $i++) $apply('filter ' . $i);
$full->now += 500;
$check(PatientHistoryReturn::restore($full, $patient, $oldest) === ['q'=>'applied'], 'Applied selection exists at capacity');
$check($apply('applied') === $oldest, 'Reusing identical filters preserves their reference');
$pending = $apply('draft');
$check(PatientHistoryReturn::restore($full, $patient, $oldest) === ['q'=>'applied'], 'Saving a draft preserves the reused applied selection');
$check(PatientHistoryReturn::restore($full, $patient, $nextOldest) === null && count($full->expires) === 16,
    'Evict the least recently used selection at capacity');
$check(PatientHistoryReturn::restoreLedgerDraft($full, $patient, $pending)['q'] === 'draft', 'Pending draft survives');
foreach ([['user_id'=>9], ['active_clinic_id'=>13], ['is_impersonating'=>true,'impersonated_clinic_id'=>12]] as $change) {
    $other = clone $full;
    $other->scope = $change + $full->scope;
    $check(PatientHistoryReturn::restore($other, $patient, $oldest) === null, 'Reused filter stays scoped');
    $check(PatientHistoryReturn::remember($other, $patient, ['q'=>'applied'] + $ledgerQuery)['filter_ref'] !== $oldest,
        'Identical filters in another scope cannot reuse the reference');
}
$check(PatientHistoryReturn::remember(clone $full, 102, ['q'=>'applied'] + $ledgerQuery)['filter_ref'] !== $oldest,
    'Identical filters for another patient cannot reuse the reference');
$full->now += 101;
$check(PatientHistoryReturn::restore($full, $patient, $oldest) === null
    && PatientHistoryReturn::restoreLedgerDraft($full, $patient, $pending)['q'] === 'draft', 'Reuse leaves the original expiry intact');

$none = ['filter_ref'=>null, 'page_ref'=>null];
$check($save($empty) === $none && count($session->temp) === 1, 'Ordinary visits save nothing');
$cursor = ['event_at'=>'2023-11-14 22:14:11', 'source_rank'=>0, 'source_order'=>0, 'id'=>51];
$filters = ['q'=>'فحص & review', 'start'=>'2023-11-14', 'end'=>'2023-11-15'];
$selection = $filters + ['tab'=>'examinations', 'before'=>$cursor];
$refs = $save($selection + ['return_to'=>'//foreign.invalid', 'notes'=>'not a filter']);
$check($read($refs['filter_ref']) === $filters, 'Resident tabs use only shared filters');
$restoreDraft = static fn($token) => PatientHistoryReturn::restoreLedgerDraft($session, $patient, $token);
$check($restoreDraft($refs['filter_ref']) === $filters, 'Draft uses existing scoped filters');
$check($restoreDraft('clear') === ['q'=>'', 'start'=>'', 'end'=>''], 'Explicit clear preserves the applied selection');
$check($restoreDraft($refs['page_ref']) === null, 'A page cursor cannot become a draft');
$check(PatientHistoryReturn::restoreLedgerDraft($session, 102, $refs['filter_ref']) === null, 'Different patient');
$check($read($refs['page_ref']) === $selection, 'Only validated query fields and continuation');
$check($save($selection) === $refs && count($session->temp) === 3, 'Same selection reuses references');
$check(PatientHistoryReturn::restore($session, 102, $refs['page_ref']) === null, 'Patient isolation');
foreach (['', 'abc', [], $refs['page_ref']."\n", str_repeat('0', 33)] as $token) {
    $check($read($token) === null && $restoreDraft($token) === null, 'Invalid reference');
}
$scope = $session->scope;
foreach ([['user_id'=>9], ['active_clinic_id'=>13], ['global_mode'=>true],
    ['is_impersonating'=>true,'impersonated_clinic_id'=>12]] as $changed) {
    $session->scope = $changed + $scope;
    $check($read($refs['page_ref']) === null && $restoreDraft($refs['filter_ref']) === null, 'Other actor, clinic or mode');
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
$check($restoreDraft($single['filter_ref']) === ['q'=>'0', 'start'=>'', 'end'=>''], 'Missing fields and literal zero');
$session->removeTempdata('patient_history_' . $single['filter_ref']);
$check($restoreDraft($single['filter_ref']) === null, 'Expired draft');
$page = $save(['before'=>$cursor] + $empty);
$check($page['filter_ref'] === null && $read($page['page_ref']) === ['tab'=>'examinations','before'=>$cursor], 'Cursor without filters');

$directory = clone $session;
$directory->scope = ['user_id'=>8, 'active_clinic_id'=>12];
$term = 'نور 0012';
$list = PatientHistoryReturn::rememberDirectory($directory, $term, 100, 100, 'asc');
$check(is_string($list) && preg_match('/^[a-f0-9]{32}$/D', $list), 'Opaque directory ref');
$check(PatientHistoryReturn::restoreDirectory($directory, $list) === [
    'search'=>$term, 'start'=>100, 'length'=>100, 'sort'=>'asc',
], 'Directory state excludes patient records');
$check(PatientHistoryReturn::restore($directory, 101, $list) === null, 'No cross-purpose ref');
$check(PatientHistoryReturn::rememberDirectory($directory, $term, 100, 100, 'asc') === $list, 'Same directory state reuses the ref');
$ledger = PatientHistoryReturn::rememberFinance($directory, $term, 10, 10, '0:asc');
$check(is_string($ledger) && preg_match('/^[a-f0-9]{32}$/D', $ledger), 'Opaque finance ref');
$check(PatientHistoryReturn::restoreFinance($directory, $ledger) === [
    'search'=>$term, 'start'=>10, 'length'=>10, 'sort'=>'0:asc',
], 'Restore finance filters and paging');
$check(PatientHistoryReturn::restoreDirectory($directory, $ledger) === null
    && PatientHistoryReturn::restoreFinance($directory, $list) === null, 'Separate finance and patient searches');
foreach ([['user_id'=>99],['active_clinic_id'=>4],['global_mode'=>true],['is_impersonating'=>true,'impersonated_clinic_id'=>12]] as $change) {
    $directory->scope = $change + ['user_id'=>8, 'active_clinic_id'=>12];
    $check(PatientHistoryReturn::restoreDirectory($directory, $list) === null, 'Different directory scope');
    $check(PatientHistoryReturn::restoreFinance($directory, $ledger) === null, 'Different finance scope');
}
$directory->scope = ['user_id'=>8, 'active_clinic_id'=>12];
for ($i=0; $i<18; $i++) PatientHistoryReturn::rememberDirectory($directory, 'file '.$i, 0, 50, 'desc');
$check(PatientHistoryReturn::restoreDirectory($directory, $list) === null, 'Bounded directory state');
$visit = PatientHistoryReturn::rememberVisitSearch($directory, 'نور');
$check(is_string($visit) && PatientHistoryReturn::visitSearch($directory, $visit) === 'نور', 'Restore calendar term');
$check(PatientHistoryReturn::restoreDirectory($directory, $visit) === null, 'No directory reference crossover');
$check(PatientHistoryReturn::rememberVisitSearch($directory, 'نور') === $visit, 'Reuse the current calendar reference');
$check(PatientHistoryReturn::rememberVisitSearch($directory, str_repeat('a', 1025)) === null, 'Bounded term');
$directory->scope['active_clinic_id']++;
$check(PatientHistoryReturn::visitSearch($directory, $visit) === null, 'Clinic switch rejects calendar search');
echo "PASS patient history references, expiry, scope, reuse and capacity\n";

require __DIR__.'/../../app/Libraries/StudioContext.php';
function session($key = null) {
    global $directory;
    return $key === null ? $directory : $directory->get($key);
}
$request = new class {
    public string $marker;
    public array $query = [];
    public bool $optIn = true;
    public function getPost($key) { return $this->optIn && $key === 'registry_return' ? '1' : null; }
    public function getGet($key) { return $this->query[$key] ?? null; }
    public function isAJAX() { return true; }
    public function hasHeader($key) { return $key === 'X-Studio-Context'; }
    public function getHeaderLine($key) { return $this->marker; }
};
$directory->scope = ['user_id'=>8,'active_clinic_id'=>12,'clinic_visit_id'=>4,'active_clinic_membership_id'=>6];
$request->marker = App\Libraries\StudioContext::marker();
foreach (['examination'=>['1:asc','overdue_draft'], 'treatment'=>['3:desc','on_hold']] as $kind=>[$sort,$filter]) {
    foreach (['Lina Gray','ليلى حسن'] as $term) {
        $remember = fn() => PatientHistoryReturn::clinicalPage($request,$kind,$term,100,50,$sort,$filter);
        $request->optIn = false;
        $check($remember() === [], 'Existing feeds do not opt in');
        $request->optIn = true;
        $result = $remember();
        $check(preg_match('/^[a-f0-9]{32}$/D',$result['list_ref']) === 1 && $remember() === $result, 'Opaque reusable selection');
        $request->query = $result + ['row'=>'75'];
        $restore = fn() => PatientHistoryReturn::clinicalSelection($request,$kind);
        $check($restore() === ['registry_selection'=>['search'=>$term,'start'=>100,'length'=>50,'sort'=>$sort,'filter'=>$filter,'row'=>75]],'Bilingual list return');
        $expired = ['registry_expired'=>true];
        $other = $kind === 'examination' ? 'treatment' : 'examination';
        $check(PatientHistoryReturn::clinicalSelection($request,$other) === $expired, 'Different registry');
        foreach (['clinic_visit_id','active_clinic_membership_id','user_id','active_clinic_id'] as $key) {
            $directory->scope[$key]++;
            $check($restore() === $expired && $remember() === [], 'Stale context '.$key);
            $directory->scope[$key]--;
        }
        $directory->now += 600;
        $check($restore() === $expired, 'Expired reference');
        $check(PatientHistoryReturn::clinicalPage($request,$kind,$term,3,50,$sort,$filter) === [], 'Invalid offset');
        $check(PatientHistoryReturn::clinicalPage($request,$kind,$term,0,50,$sort,'unknown') === [], 'Invalid filter');
    }
}
echo "PASS EN/AR clinical list references, opt-in, filters, expiry and context changes\n";
