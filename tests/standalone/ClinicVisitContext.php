<?php
// Real clinic selection and Studio marker with an in-memory session, no model or DB.
use App\Libraries\StudioContext;
use App\Services\ClinicService;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../../app/Libraries/StudioContext.php';
require __DIR__.'/../../app/Services/ClinicService.php';

function session($key) { return $GLOBALS['store']->get($key); }
function check(bool $ok, string $case): void { if (!$ok) throw new RuntimeException($case); }
$store = new class {
    public array $state = ['user_id'=>2];
    public function get($key) { return $this->state[$key] ?? null; }
    public function set($key, $value) { $this->state[$key] = $value; }
    public function remove($keys) { foreach ($keys as $key) unset($this->state[$key]); }
};
$clinics = new class($store) extends ClinicService {
    public function __construct($store) { $this->session = $store; }
};
$request = new class {
    public string $field;
    public ?string $header = null;
    public function hasHeader($name) { return $this->header !== null; }
    public function getHeaderLine($name) { return $this->header; }
    public function getPost($name) { return $this->field; }
};
$a = ['clinic_id'=>1, 'role_id'=>3, 'id'=>11];
$b = ['clinic_id'=>2, 'role_id'=>3, 'id'=>12];
$clinics->setContext($a);
$registration = StudioContext::registrationReplayMarker();
$request->field = $before = StudioContext::marker();
check(StudioContext::matchesSubmission($request) && StudioContext::matchesSubmission($request), 'unchanged retry');
$clinics->setContext($b);
check(!StudioContext::matchesSubmission($request), 'other clinic');
check(StudioContext::registrationReplayMarker() !== $registration, 'registration crossed clinics');
$clinics->setContext($a);
check(!StudioContext::matchesSubmission($request), 'old confirmation accepted after A to B to A');
check(StudioContext::registrationReplayMarker() === $registration, 'registration lost on return');
$request->header = StudioContext::marker($store);
check(!StudioContext::matchesSubmission($request), 'fresh header cannot rescue stale form');
$request->field = $request->header;
check(StudioContext::matchesSubmission($request), 'fresh form');
$request->header = $before;
check(!StudioContext::matchesSubmission($request), 'stale header cannot rescue fresh form');
$store->state['is_impersonating'] = true;
$store->state['impersonation_visit'] = ['id'=>'first'];
$visit = StudioContext::marker();
$supportRegistration = StudioContext::registrationReplayMarker();
$store->state['impersonation_visit'] = ['id'=>'second'];
check(StudioContext::marker() !== $visit, 'support visit reused');
check(StudioContext::registrationReplayMarker() !== $supportRegistration, 'registration crossed support visits');
echo "Clinic visit confirmation checks passed\n";
