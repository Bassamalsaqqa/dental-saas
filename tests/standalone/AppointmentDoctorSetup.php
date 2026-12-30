<?php
// No bootstrap, network, database or files written. Exercise the production controllers
// and presenters with synthetic, in-memory substitutions for each external dependency.
namespace CodeIgniter\Exceptions { class PageNotFoundException extends \Exception {} }
namespace App\Services {
    class AppointmentSchedulingService {
        public array $saved = [];
        function createForClinic($clinic, $data, $actor, $source) {
            check([$clinic, $actor, $source] === [4, 9, 'session'], 'authorized scheduling writer');
            if ($GLOBALS['rejectBooking']) return ['success'=>false,
                'code'=>$GLOBALS['rejectBooking'] === true ? 'SLOT_UNAVAILABLE' : $GLOBALS['rejectBooking'],
                'message'=>lang('DoctorSchedulingOutcome.' . match ($GLOBALS['rejectBooking']) {
                    'PROCEDURE_REQUIRES_UPCOMING' => 'procedureRequiresUpcoming',
                    'EXECUTION_ERROR' => 'failed',
                    default => 'unavailable',
                })];
            $this->saved[] = $data;
            return ['success'=>true];
        }
    }
    class ProviderDirectoryService {
        public static function isDoctorRole($slug) { return in_array($slug, ['doctor','senior_doctor'], true); }
        function getBookingContext($id) { return $GLOBALS['context']; }
        function findBookable($clinic, $id) { return in_array($id, array_column($GLOBALS['context']['providers'], 'user_id'), true); }
    }
    // The booking fixture renders the doctor form without a role-permissions database.
    class MembershipReview {
        public static function roles(array $roles): array {
            $reviews = [];
            foreach ($roles as $role) {
                $reviews[$role['id']] = \App\Libraries\RecordRevision::of('role', $role, $GLOBALS['doctorGrants'][$role['id']] ?? []);
            }
            return $reviews;
        }
        public static function selected($reviews, int $id): string {
            return json_decode((string) $reviews, true)[$id] ?? '';
        }
    }
    class ClinicMembershipService {
        public function createMemberWithIdentity($clinic, $data, $role, $actor, $withoutLogin) {
            check([$clinic, $actor, $role, $data['doctor_only'], $withoutLogin] === [4, 9, 3, true, true], 'doctor without login');
            check($data['role_revision'] === MembershipReview::roles($GLOBALS['doctorRoles'])[$role], 'submitted reviewed doctor role');
            if ($GLOBALS['rejectDoctor']) return ['success'=>false, 'message'=>'Check doctor'];
            $GLOBALS['context']['providers'][] = ['user_id'=>77, 'name'=>'Test Doctor'];
            return ['user_id'=>77, 'success'=>true, 'message'=>'OK'];
        }
    }
}
namespace App\Models {
    class RoleModel {
        function staffRoleDirectory(int $clinic) {
            check($clinic === 4, 'doctor roles scoped to current clinic');
            $roles = $GLOBALS['doctorRoles'];
            $labels = new \App\Libraries\RoleLabels($roles);
            $names = [];
            foreach ($roles as $role) $names[$role['id']] = $labels->name($role);
            return compact('roles', 'names');
        }
    }
}
namespace Config { class Services { static function validation() {} } }
namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController {
        protected $request, $ionAuth, $validator, $response;
        function prepare($query = [], $post = []) {
            $this->response = new class {
                function setStatusCode($status) { $this->status = $status; return $this; }
                public int $status = 200;
                function setHeader($name, $value) { check($name === 'Cache-Control' && str_contains($value, 'no-store'), 'private response'); }
                function setJSON($payload) { return [$this->status, $payload]; }
            };
            $this->ionAuth = new class { function getUserId() { return session('user_id'); } };
            $this->validator = new class {
                public $errors;
                function getErrors() { return $this->errors; }
            };
            $this->request = new class($query, $post) {
                function __construct(public $query, public $post) {}
                function getGet($key = null) { return $key === null ? $this->query : ($this->query[$key] ?? null); }
                function getPost($key = null) { if ($key === null) return $this->post; return is_array($key) ? array_intersect_key($this->post, array_flip($key)) : ($this->post[$key] ?? null); }
                function getHeaderLine($key) { return $GLOBALS['intakeHeader'] ?? ''; }
                function isAJAX() { return !empty($GLOBALS['ajax']); }
            };
            return $this;
        }
        protected function hasPermission($module, $action) { return has_permission($module, $action); }
        function normalizeDateOnly($value) { return $value; }
        function normalizePostedDateOnly($field) { return $this->request->getPost($field); }
        function sanitizeInternalReturnTo($value) { return preg_match('~^(appointment|patient/)~', (string) $value) ? $value : null; }
        function getCurrentUser() { return (object) ['id'=>session('user_id')]; }
        function validateData($data, $rules) {
            check($data === $this->request->getPost(), 'validate only submitted fields');
            $this->validator->errors = ['appointment_time'=>'Select a time'];
            return (bool) $this->request->getPost('appointment_time');
        }
        function validateCredentialForm($rules) {
            check(isset($rules['password']) === ($this->request->getPost('with_login') === '1'), 'optional login rules');
            $this->validator->errors = ['first_name'=>'Check name'];
            return (bool) $this->request->getPost('first_name');
        }
        function redirectAfterWorkflow($target, $prefixes, $override, $readPost) {
            check(!$readPost && (!$override || $override === $target), 'fixed destination');
            return redirect()->to(base_url($target));
        }
        function view($path, $data) {
            $GLOBALS['languageRetry'] = $data['languageRetry'] ?? null;
            return view($path, $data);
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2).'/app/');
    require_once APPPATH.'Libraries/ApiRuntimeContext.php';
    require_once APPPATH.'Libraries/StudioContext.php';
    require_once APPPATH.'Libraries/PersonNameSearch.php';
    require_once APPPATH.'Libraries/PatientRegistrationKey.php';
    function config($name) {
        if ($name !== 'Session') throw new RuntimeException('Unexpected config');
        return (object) ['expiration'=>7200];
    }
    foreach (['Config/Permissions','Controllers/Appointment','Controllers/Users','Libraries/ProviderDisplayLabel',
        'Libraries/AppointmentLabels','Libraries/AppointmentRoomLabel','Libraries/RecordRevision','Libraries/RoleLabels',
        'Services/AppointmentStageReview','Services/AppointmentEffectiveSchedule',
        'Libraries/DirectoryReturn','Libraries/FormRetry','Libraries/PatientHistoryReturn','Libraries/BookingPatient','Libraries/BookingDraft','Services/AppointmentVisitStageService','Services/ClinicSchedulingSettings'] as $path) require APPPATH.$path.'.php';
    set_error_handler(static fn($code, $text) => throw new ErrorException($text));
    $checks = $bookingChecks = 0;
    function check($value, $message) {
        if (!$value) throw new RuntimeException($message);
        $GLOBALS['checks']++;
    }
    function session($key = null) { return $key === null ? $GLOBALS['session'] : $GLOBALS['session']->get($key); }
    function redirect() { return new class {
        public $url;
        function to($target) { $this->url = $target; return $this; }
        function back() { return $this->to('/previous'); }
        function with($key, $value) { session()->data[$key] = $value; return $this; }
    }; }
    function base_url($path) { return '/'.$path; }
    function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
    function old($key, $default = null) { return session('_ci_old_input')['post'][$key] ?? $default; }
    function has_permission($module, $action) {
        if ($module === 'appointments' && $action === 'create') $GLOBALS['bookingChecks']++;
        return in_array($module, ['users','settings','appointments','patients'], true)
            && !in_array($GLOBALS['denied'], [$module, "$module.$action"], true);
    }
    function workflow_cancel($path, $return) { return base_url($return ?: $path); }
    function workflow_back($path, $return) { return workflow_cancel($path, $return); }
    function workflow_context_url($path, $return) { return base_url($path.'?return_to='.$return); }
    function formatDate($date) { return $date; }
    function formatTime($time) { return $time; }
    function getAppointmentDuration() { return 30; }
    function helper() {}
    function asset_version() { return 'local'; }
    function csrf_field() { return ''; }
    function lang($key) {
        [$group,$field] = explode('.', $key, 2);
        static $labels = [];
        $locale = $GLOBALS['locale'];
        $labels[$locale][$group] ??= require APPPATH."Language/$locale/$group.php";
        return $labels[$locale][$group][$field] ?? $key;
    }
    function view($path, $data = []) { return (new class {
        function extend() {}
        function section() {}
        function endSection() {}
        function render($path, $data) {
            extract($data);
            ob_start();
            include APPPATH."Views/$path.php";
            return ob_get_clean();
        }
    })->render($path, $data); }
    function retryQuery($redirect) {
        check(preg_match('~^/appointment/create\?retry=([a-f0-9]{32})$~D', $redirect->url, $m), 'private booking retry');
        return ['retry'=>$m[1]];
    }
    function missingRetry(callable $open, string $message) {
        try {
            $open();
        } catch (CodeIgniter\Exceptions\PageNotFoundException) {
            check(true, $message);
            return;
        }
        throw new RuntimeException($message);
    }
    function setupQuery($html) {
        check(preg_match('~href="/users/create\?from=hours&amp;resume_booking=([a-f0-9]{48})"~', $html, $m), 'opaque doctor setup link');
        return ['from'=>'hours', 'resume_booking'=>$m[1]];
    }
    function checkAgainQuery($html) {
        check(preg_match('~href="/appointment/create\?resume_booking=([a-f0-9]{48})"~', $html, $m), 'opaque refresh link');
        return ['resume_booking'=>$m[1]];
    }
    function postedFields($html, $action = '/appointment/store') {
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NONET);
        $xpath = new DOMXPath($doc);
        $form = '//form[@action="'.$action.'"]';
        check($xpath->evaluate("count($form/input[@name='rendered_context'])") === 1.0
            && $xpath->evaluate("string($form/input[@name='rendered_context']/@value)") === App\Libraries\StudioContext::marker(),
            'booking context');
        $fields = [];
        foreach ($xpath->query("$form//input[@name] | $form//select[@name] | $form//textarea[@name]") as $node) {
            if (($action === '/users/store' && $node->hasAttribute('disabled'))
                || ($node->getAttribute('type') === 'checkbox' && (!$node->hasAttribute('checked') || $node->hasAttribute('disabled')))) continue;
            $fields[$node->getAttribute('name')] = match ($node->tagName) {
                'select' => $xpath->evaluate('string(option[@selected]/@value)', $node),
                'textarea' => $node->textContent,
                default => $node->getAttribute('value'),
            };
        }
        return $fields;
    }
    $appointments = new class extends App\Controllers\Appointment {
        function __construct() {
            $this->visitStageService = new App\Services\AppointmentVisitStageService();
            $this->db = new class {
                public bool $open = false;
                function transBegin() { check(!$this->open, 'no nested transition'); return $this->open = true; }
                function transRollback() { check($this->open, 'transition rollback'); $this->open = false; }
            };
            $this->appointmentModel = new class {
                function findForUpdateByClinic($clinic, $id) {
                    check([$clinic, $id] === [4, 91], 'scoped visit');
                    return ['id'=>91, 'clinic_id'=>4, 'patient_id'=>42, 'status'=>'checkout'];
                }
            };
            $this->providerDirectoryService = new App\Services\ProviderDirectoryService();
            $this->schedulingService = new App\Services\AppointmentSchedulingService();
            $this->patientModel = new class {
                function where($column, $id) { check([$column,$id] === ['clinic_id',4], 'scope patient'); return $this; }
                function find($id) {
                    check((int) $id === 42, 'original patient only');
                    return ['id'=>42,'first_name'=>'Test','last_name'=>'Patient'];
                }
            };
        }
        protected function assessCheckoutCompletion(int $clinicId, int $id): array {
            return ['issue_codes'=>['balance_due']];
        }
        protected function authorizeCheckoutCompletion(array $assessment, bool $override, ?string $reason): array {
            check($override && $reason === '<short>', 'checkout reason assessed by server');
            throw new DomainException('Private checkout issue');
        }
        function saved() { return $this->schedulingService->saved; }
    };
    $return = new ReflectionMethod(App\Controllers\Appointment::class, 'appointmentDateReturnTo');
    $list = 'appointments?view=all&date=2026-12-29&status=booked&page=2&search_ref='.str_repeat('a',32);
    check($return->invoke($appointments, $list, '2026-12-30', 91) === $list.'#visit-91', 'edit restores filtered visit');
    check($return->invoke($appointments, $list, '2026-12-30') === $list, 'creation keeps the original list');
    check($return->invoke($appointments, 'appointments?date=2026-12-29', '2026-12-30', 91)
        === 'appointments?date=2026-12-30#visit-91', 'day follows the edited visit');
    foreach (['dashboard', 'patient/42', 'appointment/91', 'appointment/calendar?date=2026-12-30'] as $other) {
        check($return->invoke($appointments, $other, '2026-12-30', 91) === $other, 'no list focus on other destinations');
    }
    $users = new class extends App\Controllers\Users {
        function __construct() {
            $this->roleModel = new App\Models\RoleModel();
            $this->permissionService = new class {
                function hasPermission($id,$module,$action) { return has_permission($module,$action); }
            };
        }
    };
    foreach (['en','ar'] as $locale) {
        $denied = '';
        $doctorRoles = [['id'=>3, 'slug'=>'doctor', 'name'=>'Doctor', 'clinic_id'=>null, 'is_system'=>1],
            ['id'=>8, 'slug'=>'senior_doctor', 'name'=>'Senior', 'clinic_id'=>4],
            ['id'=>19, 'slug'=>'senior_doctor', 'name'=>'Senior', 'clinic_id'=>null]];
        $doctorGrants = [19=>[15=>1]];
        $rejectBooking = $rejectDoctor = false;
        $session = new class {
            public $data = ['active_clinic_id'=>4, 'user_id'=>9, 'active_clinic_membership_id'=>17], $temp = [], $now = 0;
            function get($key) { return $this->data[$key] ?? null; }
            function getFlashdata($key) { return $this->get($key); }
            function set($key, $value) {
                check($this->getTempdata($key) !== null, 'only update a live draft');
                $this->temp[$key][0] = $value;
            }
            function getTempKeys() { return array_keys($this->temp); }
            function setTempdata($key, $value, $ttl) { $this->temp[$key] = [$value, $ttl + $this->now]; }
            function getTempdata($key) { return ($this->temp[$key][1] ?? 0) > $this->now ? $this->temp[$key][0] : null; }
            function removeTempdata($key) { unset($this->temp[$key]); }
        };
        $context = ['providers'=>[], 'rooms'=>[['id'=>31,'name'=>'One'],['id'=>32,'name'=>'Two']], 'chair_options'=>[]];
        $page = ['patient_id'=>'42', 'appointment_date'=>'2027-05-03','appointment_time'=>'10:15:00',
            'clinical_procedure_id'=>'46', 'examination_id'=>'23',
            'appointment_type'=>'cleaning','duration'=>'45','room_id'=>'32','return_to'=>'appointment/calendar?date=2027-05-03'];
        $denied = 'users';
        check(!str_contains($appointments->prepare($page)->create(), 'users/create'), 'denied doctor link');
        $denied = '';
        $expired = setupQuery($appointments->prepare($page)->create());
        $session->now += 901;
        check($users->prepare($expired)->create()->url === '/appointment/create', 'expired setup');

        $rejectBooking = true;
        $failed = $appointments->prepare([], $page + ['provider_user_id'=>'71', 'notes'=>'Private <note> & text', 'password'=>'unrelated'])->store();
        $rejectBooking = false;
        $setup = setupQuery($appointments->prepare(retryQuery($failed))->create());
        $session->data['_ci_old_input']['post'] = [
            'patient_id'=>'99','clinical_procedure_id'=>'98','examination_id'=>'97','return_to'=>'patient/99',
            'first_name'=>'unrelated', 'last_name'=>'unrelated', 'phone'=>'0000000000','email'=>'unrelated@example.test',
            'with_login'=>'1', 'role'=>'8', 'notes'=>'unrelated', 'appointment_time'=>'09:12', 'room_id'=>'98',
        ];
        $session->data['errors'] = ['first_name'=>'unrelated'];
        $session->data['error'] = 'unrelated';
        $denied = 'appointments.create';
        $beforeDrafts = $session->temp;
        $blocked = view('appointment/partials/studio_booking_fields', ['booking_context'=>$context]);
        check($session->temp === $beforeDrafts && !str_contains($blocked, 'users/create')
            && !str_contains($blocked, 'resume_booking='), 'no denied draft or setup link');
        $denied = '';
        $bookingChecks = 0;
        $dialog = setupQuery(view('appointment/partials/studio_booking_fields', ['booking_context'=>$context,
            'requested_date'=>'2027-05-09', 'bookingReturn'=>'appointments?date=2027-05-09']));
        check($bookingChecks === 1, "fresh draft authorization checks: $bookingChecks");
        check($setup !== $dialog && !str_contains(serialize($session->temp), 'unrelated'), 'independent allowlisted drafts');
        $html = $users->prepare($setup)->create();
        check(substr_count($html, 'name="rendered_context" value="'.App\Libraries\StudioContext::marker().'"') === 1,
            'doctor setup context');
        check(str_contains($html, 'name="resume_booking" value="'.$setup['resume_booking'].'"')
            && str_contains($html, 'data-login-fields hidden') && !str_contains($html, 'Private') && !str_contains($html, 'Patient')
            && !str_contains($html, 'unrelated') && !str_contains($html, '0000000000') && !str_contains($html, 'value="8" selected'),
            'setup carries no booking or patient details');
        check(substr_count($html, '/appointment/create?resume_booking='.$setup['resume_booking']) === 2, 'back and cancel');
        $offered = postedFields($html, '/users/store');
        check($offered['role'] === '3' && !isset($offered['with_login']), 'default doctor without login');
        $reviews = json_decode($offered['role_reviews'], true, 3, JSON_THROW_ON_ERROR);
        check($reviews === App\Services\MembershipReview::roles($doctorRoles), 'original role reviews on matching doctor names');
        foreach ([8=>'UserRole.clinicScope', 19=>'Studio.rolePlatformScope'] as $roleId=>$scope) {
            check(preg_match('~<option value="'.$roleId.'"\s*>\s*'.lang($scope).' · Senior\s*</option>~u', $html),
                'scope for doctor role '.$roleId);
        }
        $details = ['first_name'=>'Test','last_name'=>'Doctor','return_to'=>'https://invalid.test'];
        $post = $details + $offered;
        foreach (['active_clinic_id'=>8, 'user_id'=>7, 'active_clinic_membership_id'=>18, 'is_impersonating'=>true, 'global_mode'=>true] as $field=>$value) {
            $before = $session->get($field);
            $session->data[$field] = $value;
            check($users->prepare([], $post)->store()->url === '/appointment/create', "reject setup $field");
            check($appointments->prepare($setup)->create()->url === '/appointment/create', "reject restore $field");
            $session->data[$field] = $before;
        }
        foreach (['settings','appointments'] as $denied) {
            check($users->prepare([], $post)->store()->url === '/appointment/create', "reject missing $denied");
        }
        $denied = '';
        check($users->prepare([], ['from'=>'doctors'] + $post)->store()->url === '/appointment/create', 'source mismatch');
        $invalid = ['first_name'=>'', 'last_name'=>'Retry & test', 'phone'=>'1234567890', 'role'=>'8',
            'with_login'=>'1', 'email'=>'doctor@example.test', 'password'=>'secret1', 'password_confirm'=>'secret2', 'notes'=>'unrelated'];
        check($users->prepare([], $invalid + $offered)->store()->url === '/users/create?'.http_build_query($setup), 'retry the same setup');
        $retry = $users->prepare($setup)->create();
        foreach (['Retry &amp; test','1234567890','value="8" selected','data-doctor-login checked',
            'doctor@example.test','Check name','aria-invalid="true"'] as $fragment) {
            check(str_contains($retry, $fragment), "doctor retry $fragment");
        }
        check(!preg_match('/secret[12]|unrelated/', serialize($session->temp).$retry), 'no passwords or unrelated fields');
        check(!str_contains($users->prepare($dialog)->create(), 'Retry'), 'another tab cannot recover this doctor');
        $doctorGrants[8] = [15=>1];
        $changedDoctor = $users->prepare($setup)->create();
        check(postedFields($changedDoctor, '/users/store')['role'] === ''
            && str_contains($changedDoctor, lang('UserRole.chooseRoleAgain'))
            && str_contains($changedDoctor, 'doctor@example.test'), 'changed grants clear only the booking role');
        unset($doctorGrants[8]);
        check(postedFields($users->prepare($setup)->create(), '/users/store')['role'] === '', 'reopening cannot renew a cleared grant');
        $rejectDoctor = true;
        $users->prepare([], $post)->store();
        $retry = $users->prepare($setup)->create();
        check(str_contains($retry, 'Check doctor') && str_contains($retry, 'data-login-fields hidden')
            && !str_contains($retry, 'doctor@example.test') && !str_contains($retry, 'Check name'), 'clear login and prior validation');
        $rejectDoctor = false;
        check(!$context['providers'], 'no writes on denial or validation');
        $redirect = $users->prepare([], $post)->store()->url;
        check(preg_match('~^/appointment/create\?resume_booking=([a-f0-9]{48})$~D', $redirect, $m), 'fixed opaque redirect');
        check($users->prepare([], $post)->store()->url === '/appointment/create', 'no duplicate setup');
        $return = ['resume_booking'=>$m[1]];
        check(!str_contains(serialize($session->temp), 'Check doctor'), 'retire doctor retry');
        check($users->prepare([], $return + $post)->store()->url === '/appointment/create', 'return token cannot provision');
        $html = $appointments->prepare($return + ['patient_id'=>99, 'date'=>'2027-06-01'])->create();
        foreach (['Test Patient', '2027-05-03', '"selectedTime":"10:15"', 'value="45" list="duration-presets"',
            'value="32" selected','value="77"','value="cleaning" selected','Private &lt;note&gt; &amp; text'] as $fragment) {
            check(str_contains($html, $fragment), "restored $fragment");
        }
        check(!preg_match('~<option value="77"[^>]*selected~', $html), 'new doctor must be chosen explicitly');
        $form = postedFields($html);
        foreach (['return_to','examination_id','clinical_procedure_id'] as $key) {
            check($form[$key] === $page[$key], "scoped hidden $key");
        }
        check($form['resume_booking'] === $return['resume_booking'] && !str_contains($html, 'unrelated')
            && str_contains($html, '"clinicalProcedureId":46') && !str_contains($html, 'data-booking-patient'), 'scoped booking');
        $denied = 'appointments';
        check($appointments->prepare($return)->create()->url === '/appointment/create'
            && $appointments->prepare([], $form)->store()->url === '/appointment/create', 'deny after booking permission loss');
        $denied = '';
        $originalLocale = $locale;
        $locale = $locale === 'ar' ? 'en' : 'ar';
        check(postedFields($appointments->prepare($return)->create()) === $form, 'language change preserves draft');
        $locale = $originalLocale;
        $form['provider_user_id'] = '77'; // Receptionist explicitly chose this doctor.
        check($form['appointment_time'] === '10:15', 'native booking restores the intended time for review');
        $form['appointment_time'] = ''; // Clear the restored time to exercise the required-field retry.
        $form['notes'] = 'Edited & retained';
        $failed = $appointments->prepare([], $form + ['password'=>'unrelated'])->store();
        check($failed->url !== $redirect
            && !str_contains(serialize($session->temp), 'unrelated'), 'rejected save has an independent, allowlisted retry');
        $again = $appointments->prepare(retryQuery($failed))->create();
        check(str_contains($again, 'Test Patient') && str_contains($again, 'Edited &amp; retained')
            && str_contains($again, 'href="#appointmentTime"') && str_contains($again, lang('UI.validationReviewHighlightedFields')) && postedFields($again) === $form, 'booking validation preserves current edits');
        $form['appointment_time'] = '10:45';
        $form['notes'] = '';
        $rejectBooking = true;
        $failed = $appointments->prepare([], $form)->store();
        $again = $appointments->prepare(retryQuery($failed))->create();
        $pendingSwitch = $languageRetry;
        check(str_contains($again, lang('DoctorSchedulingOutcome.unavailable')) && str_contains($again, 'href="#appointmentTime"') && str_contains($again, '"selectedTime":"10:45"')
            && postedFields($again)['notes'] === '', 'writer rejection keeps cleared notes');
        $rejectBooking = false;
        $saved = count($appointments->saved());
        check($appointments->prepare([], $form)->store()->url === '/'.$page['return_to'], 'save returns to source');
        check($appointments->prepare($return)->create()->url === '/appointment/create'
            && $appointments->prepare([], $form)->store()->url === '/appointment/create'
            && count($appointments->saved()) === $saved + 1, 'successful booking consumes return');
        check($appointments->prepare(['retry'=>$pendingSwitch])->create()->url === '/appointment/create',
            'a language link cannot resurrect a consumed setup return');
        $html = $appointments->prepare($dialog)->create();
        check(str_contains($html, '2027-05-09') && !str_contains($html, 'Private') && str_contains($html, 'data-booking-patient')
            && !isset(postedFields($html)['clinical_procedure_id']) && !isset(postedFields($html)['examination_id'])
            && !str_contains($html, 'unrelated'), 'unlinked dialog keeps intake and no hidden links');
        check($users->prepare($dialog)->create()->url === '/appointment/create', 'cancel consumes setup');
        check(count($context['providers']) === 1, 'exactly one doctor');
        $denied = 'patients.view';
        require APPPATH . 'Views/layouts/partials/studio_icons.php';
        $intake = ['booking_context'=>$context, 'bookingIntake'=>true, 'studioIcon'=>$studioIcon];
        $restricted = view('appointment/partials/studio_booking_fields', $intake);
        check(str_contains($restricted, 'data-booking-patient') && str_contains($restricted, 'data-booking-identity')
            && !str_contains($restricted, 'data-studio-patient-picker') && !str_contains($restricted, 'api/search/patients')
            && !str_contains($restricted, 'data-intake-url'), 'creation without directory access must not start a lookup');
        $denied = '';
        $regular = view('appointment/partials/studio_booking_fields', $intake);
        check(str_contains($regular, 'data-studio-patient-picker') && str_contains($regular, 'data-intake-url'),
            'authorized reception keeps search and pending intake');


        // A legacy modal and a full booking fail in different tabs. Neither may
        // write global values or borrow context from a new URL.
        $oldSession = $session->data;
        $modal = ['source_modal'=>'appointment_quick_create', 'return_to'=>'https://invalid.test',
            'appointment_time'=>'', 'provider_user_id'=>'77', 'notes'=>'First <tab>', 'rendered_context'=>'private-marker',
            'password'=>'private-password', 'csrf'=>'private-token', 'foreign'=>['nested']] + $page;
        $first = retryQuery($appointments->prepare([], $modal)->store());
        $rejectBooking = 'PROCEDURE_REQUIRES_UPCOMING';
        $second = retryQuery($appointments->prepare([], ['notes'=>'Second tab', 'provider_user_id'=>'77'] + $page)->store());
        check($first !== $second && $session->data === $oldSession, 'two isolated submissions');
        check(!preg_match('~private-|invalid\.test|appointment_quick_create|nested~', serialize($session->temp)), 'allowlisted fields only');
        foreach (['active_clinic_id'=>3, 'user_id'=>8, 'active_clinic_membership_id'=>41,
            'is_impersonating'=>true, 'global_mode'=>true] as $field=>$changed) {
            $session->data[$field] = $changed;
            missingRetry(fn() => $appointments->prepare($first)->create(), "deny changed $field");
            $session->data = $oldSession;
        }
        missingRetry(fn() => $appointments->prepare(['retry'=>['bad']])->create(), 'reject malformed token');
        missingRetry(fn() => App\Libraries\FormRetry::take(session(), 'appointment/1/edit', $first['retry']), 'cannot cross paths');
        $secondHtml = $appointments->prepare($second + ['resume_booking'=>'bad', 'patient_id'=>99, 'date'=>'2028-01-01'])->create();
        check(str_contains($secondHtml, lang('DoctorSchedulingOutcome.procedureRequiresUpcoming'))
            && str_contains($secondHtml, '"requiresUpcoming":true') && str_contains($secondHtml, 'Second tab')
            && !str_contains($secondHtml, 'First') && !str_contains($secondHtml, 'unrelated'), 'procedure retry ignores query and flash');
        $rotate = $languageRetry;
        missingRetry(fn() => $appointments->prepare($second)->create(), 'one-use only');
        $locale = $originalLocale === 'en' ? 'ar' : 'en';
        $otherLanguage = $appointments->prepare(['retry'=>$rotate])->create();
        check($languageRetry !== $rotate && postedFields($otherLanguage) === postedFields($secondHtml)
            && str_contains($otherLanguage, lang('DoctorSchedulingOutcome.procedureRequiresUpcoming')), 'translated retry with same fields');
        $locale = $originalLocale;
        $firstHtml = $appointments->prepare($first)->create();
        check(str_contains($firstHtml, 'First &lt;tab&gt;') && str_contains($firstHtml, 'href="#appointmentTime"')
            && !str_contains($firstHtml, 'Second tab') && !str_contains($firstHtml, 'invalid.test')
            && !isset(postedFields($firstHtml)['resume_booking']), 'legacy modal recovers on clean form');
        $context['providers'][] = ['user_id'=>79, 'name'=>'New doctor'];
        $changed = ['provider_user_id'=>'80', 'room_id'=>'85', 'appointment_date'=>'',
            'clinical_procedure_id'=>'', 'examination_id'=>'', 'notes'=>['bad'], 'return_to'=>'dashboard'] + $modal;
        $changedRetry = retryQuery($appointments->prepare([], $changed)->store());
        $changedHtml = $appointments->prepare($changedRetry + $page)->create();
        $current = postedFields($changedHtml);
        check($current['provider_user_id'] === '' && $current['room_id'] === '' && $current['notes'] === ''
            && $current['appointment_date'] === '' && $current['return_to'] === 'dashboard'
            && !isset($current['clinical_procedure_id']) && !isset($current['examination_id'])
            && str_contains($changedHtml, '"requiresUpcoming":false'), 'retired resources and cleared links stay unselected');
        array_pop($context['providers']);
        $session->data = ['is_impersonating'=>true, 'impersonated_clinic_id'=>4, 'impersonation_visit'=>['id'=>'one']] + $oldSession;
        $acting = retryQuery($appointments->prepare([], $modal)->store());
        $session->data['impersonation_visit']['id'] = 'two';
        missingRetry(fn() => $appointments->prepare($acting)->create(), 'cannot cross impersonation visits');
        $session->data['impersonation_visit']['id'] = 'one';
        check(str_contains($appointments->prepare($acting)->create(), 'First &lt;tab&gt;'), 'same visit may recover');
        $session->data = $oldSession;
        $expire = retryQuery($appointments->prepare([], $modal)->store());
        $session->now += 181;
        missingRetry(fn() => $appointments->prepare($expire)->create(), 'expired retry');

        $ajax = true;
        $intakeHeader = App\Libraries\BookingPatient::stage(['first_name'=>'Synthetic', 'last_name'=>'Family',
            'phone'=>'0500000000', 'created_by'=>9, 'notes'=>'<draft>', 'alert_diabetes'=>1], true);
        $lookup = ['lookup'=>'booking-intake'];
        $rejectBooking = 'PATIENT_REVIEW';
        $staged = ['patient_id'=>$intakeHeader, 'appointment_time'=>'10:45', 'clinical_procedure_id'=>'', 'examination_id'=>''] + $modal;
        [$status, $review] = $appointments->prepare([], $staged)->store();
        check($status === 422 && $review['review_intake'] && $review['message'] === lang('Studio.bookingReopenPatient'), 'inline review');
        $ajax = false;
        $stale = retryQuery($appointments->prepare([], $staged)->store());
        $reviewHtml = $appointments->prepare($stale)->create();
        check(str_contains($reviewHtml, 'data-intake-review-error') && str_contains($reviewHtml, 'data-review-intake="'.$intakeHeader.'"') && str_contains($reviewHtml, lang('Studio.bookingReopenPatient'))
            && str_contains($reviewHtml, '"selectedTime":"10:45"') && !str_contains($reviewHtml, 'value="'.$intakeHeader.'"')
            && !str_contains($reviewHtml, '0500000000'), 'review has no selection, keeps slot, fetches answers only on reopen');
        $ajax = true;
        [$status, $response] = $appointments->prepare($lookup)->create();
        check($status === 200 && $response['fields']['notes'] === '<draft>' && $response['fields']['alert_diabetes'] === 1
            && !isset($response['fields']['created_by']) && !isset($response['fields']['confirm_shared_phone']), 'editable answers only');
        foreach (['patients.view', 'patients.create'] as $denied) {
            check($appointments->prepare($lookup)->create()[0] === 404, 'recheck intake permissions');
        }
        $denied = '';
        $session->data['active_clinic_id'] = 5;
        check($appointments->prepare($lookup)->create()[0] === 404, 'no intake across clinics');
        $session->data['active_clinic_id'] = 4;
        $session->now += 901;
        check($appointments->prepare($lookup)->create()[0] === 404, 'no intake after expiry');
        $before = $session->temp;
        $valid = ['appointment_time'=>'10:45'] + $modal;
        [$http, $body] = $appointments->prepare([], ['patient_id'=>'new-'.str_repeat('a',32)] + $valid)->store();
        check($http === 422 && $body['errors']['patient_id'] === lang('Studio.bookingReviewPatient'), 'expired staged patient stays in dialog');
        foreach (['SLOT_UNAVAILABLE'=>422, 'EXECUTION_ERROR'=>500] as $rejectBooking=>$status) {
            [$http, $body] = $appointments->prepare([], $valid)->store();
            check($http === $status && $body['code'] === $rejectBooking && !$body['success'], 'dialog failure protocol');
        }
        [$http, $body] = $appointments->prepare([], $modal)->store();
        check($http === 422 && isset($body['errors']['appointment_time']) && $session->temp === $before, 'inline validation only');
        $ajax = false;
        foreach (['', 'appointments.view'] as $denied) {
            $uncertain = retryQuery($appointments->prepare([], $valid)->store());
            $warning = $appointments->prepare($uncertain)->create();
            check(str_contains($warning, lang($denied ? 'Studio.askToReconcile' : 'Studio.bookingUnconfirmed'))
                && str_contains($warning, 'href="/appointments?date=2027-05-03"') === !$denied, 'reconcile with permitted schedule');
        }
        $denied = '';
        $rejectBooking = false;

        $session->data['_ci_old_input']['post'] += ['checkout_override'=>'1', 'checkout_override_reason'=>'other visit'];
        $oldSession = $session->data;
        $complete = ['status'=>'completed', 'return_to'=>'appointment/91?return_to=dashboard',
            'checkout_override'=>'1', 'checkout_override_reason'=>'<short>', 'notes'=>'unrelated'];
        foreach (['scheduled'=>'UI.appointmentStatusStale', 'checkout'=>'UI.checkoutReviewRequired'] as $stage=>$label) {
            $revision = App\Services\AppointmentStageReview::revision(['id'=>91, 'clinic_id'=>4, 'patient_id'=>42, 'status'=>$stage]);
            $failed = $appointments->prepare([], ['expected_status'=>$stage, 'record_revision'=>$revision] + $complete)->transition(91);
            check(preg_match('~^/appointment/91\?retry=([a-f0-9]{32})&return_to=dashboard$~D', $failed->url, $m), 'visit-specific redirect');
            missingRetry(fn() => App\Libraries\FormRetry::take(session(), 'appointment/92', $m[1]), 'no other visit');
            $visit = App\Libraries\FormRetry::take(session(), 'appointment/91', $m[1]);
            check($visit['message'] === $label && $visit['draft'] === ($stage === 'checkout' ? ['checkout_override_reason'=>'<short>'] : [])
                && $session->data === $oldSession, 'no stale acknowledgement or financial details');
            $denied = 'patients';
            $visitHtml = view('appointment/show', [
                'appointment'=>['id'=>91, 'appointment_id'=>'V91', 'status'=>'checkout'] + $page,
                'deletion_protected'=>true, 'appointment_allowed_visit_stages'=>['completed'],
                'stage_revision'=>App\Services\AppointmentStageReview::revision(['id'=>91, 'clinic_id'=>4, 'patient_id'=>42, 'status'=>'checkout']),
                'appointment_checkout_completion'=>['requires_override'=>true], 'transition_retry'=>$visit,
            ]);
            $denied = '';
            check(str_contains($visitHtml, lang($label)) && !str_contains($visitHtml, 'other visit')
                && !str_contains($visitHtml, 'Private checkout issue') && !str_contains($visitHtml, 'checked')
                && str_contains($visitHtml, '&lt;short&gt;') === ($stage === 'checkout'), 'render only scoped checkout reason');
        }

        // A booking failed after the last room was retired. A different tab had a
        // procedure for this patient. Neither that URL nor old input is a draft.
        $context['rooms'] = [];
        $appointments->prepare($page)->create();
        $ordinary = array_diff_key($page, array_flip(['clinical_procedure_id','examination_id','return_to']))
            + ['provider_user_id'=>'77', 'return_to'=>'patient/42?tab=appointments&history_ref='.str_repeat('a', 32), 'notes'=>'Check <room>'];
        $rejectBooking = true;
        $failed = $appointments->prepare([], $ordinary)->store();
        $rejectBooking = false;
        $retryQuery = checkAgainQuery($appointments->prepare(retryQuery($failed) + $page)->create());
        $context['rooms'] = [['id'=>33,'name'=>'Replacement']];
        $ready = $appointments->prepare($retryQuery)->create();
        $retryFields = postedFields($ready);
        check(!isset($retryFields['clinical_procedure_id']) && !isset($retryFields['examination_id'])
            && $retryFields['room_id'] === '' && $retryFields['duration'] === '45'
            && $retryFields['appointment_type'] === 'cleaning' && $retryFields['notes'] === 'Check <room>'
            && $retryFields['appointment_date'] === $ordinary['appointment_date']
            && str_contains($ready, '"selectedTime":"10:15"'), 'no cross-tab procedure on drawer retry');
        $retryFields['room_id'] = '33';
        $retryFields['appointment_time'] = '10:15';
        check($appointments->prepare([], $retryFields)->store()->url === '/'.$ordinary['return_to'], 'return to filtered appointments tab');
        $writes = $appointments->saved();
        check(empty(end($writes)['clinical_procedure_id']), 'ordinary booking never schedules another tab’s procedure');

        $context['providers'] = $context['rooms'] = [];
        $both = setupQuery($appointments->prepare($page)->create());
        $bothDoctor = postedFields($users->prepare($both)->create(), '/users/store');
        $redirect = $users->prepare([], $details + $bothDoctor)->store()->url;
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $denied = 'settings.edit';
        $waiting = $appointments->prepare($query)->create();
        check(!str_contains($waiting, 'users/create') && !str_contains($waiting, 'setting-room-name-new')
            && str_contains($waiting, lang('DoctorScheduling.askManager')) && checkAgainQuery($waiting) === $query, 'another manager adds room');
        $context['rooms'] = [['id'=>31, 'name'=>'One']];
        $ready = $appointments->prepare($query)->create();
        check(str_contains($ready, 'Test Patient') && str_contains($ready, '"selectedTime":"10:15"')
            && postedFields($ready)['room_id'] === '', 'a retired room requires a fresh choice even with one option');
        $context['rooms'][] = ['id'=>33, 'name'=>'Three'];
        check(postedFields($appointments->prepare($query)->create())['room_id'] === '', 'multiple rooms require a fresh choice');

        $denied = '';
        $context['rooms'] = [];
        $waiting = $appointments->prepare(['provider_user_id'=>'77'] + $page)->create();
        $room = checkAgainQuery($waiting);
        check(str_contains(html_entity_decode($waiting), 'settings?tab=hours&resume_booking=' . $room['resume_booking'] . '#setting-room-name-new')
            && !str_contains($waiting, 'target="_blank"') && !str_contains($waiting, 'users/create'), 'room first, same tab and draft');
        $context['rooms'] = [['id'=>31, 'name'=>'One']];
        $ready = $appointments->prepare($room)->create();
        check(postedFields($ready)['duration'] === '45' && postedFields($ready)['provider_user_id'] === '77'
            && str_contains($ready, '"selectedTime":"10:15"'), 'room-first restoration');
        $session->now += 899;
        check(is_string($appointments->prepare($room)->create()), 'can reload while live');
        $session->now += 2;
        check($appointments->prepare($room)->create()->url === '/appointment/create', 'reload never extends lifetime');

        $context['providers'] = [];
        foreach (['settings','users',''] as $denied) {
            $drawer = view('patient/partials/context_quick_drawers', [
                'patient'=>['id'=>42], 'patient_command_base_currency'=>'ILS', 'booking_context'=>$context,
                'requested_date'=>'2027-05-07', 'requested_time'=>'10:15',
            ]);
            check(!str_contains($drawer, 'patientAppointmentDrawerForm') && !str_contains($drawer, 'data-contextual-appointment-form')
                && !str_contains($drawer, '<textarea') && !str_contains($drawer, 'type="submit"'), 'no dead-end drawer');
            if ($denied) {
                check(str_contains($drawer, lang('DoctorScheduling.askManager')) && !str_contains($drawer, 'users/create'), 'drawer asks manager');
                $drawerReturn = checkAgainQuery($drawer);
            } else {
                $drawerDoctor = postedFields($users->prepare(setupQuery($drawer))->create(), '/users/store');
                $redirect = $users->prepare([], $details + $drawerDoctor)->store()->url;
                parse_str(parse_url($redirect, PHP_URL_QUERY), $drawerReturn);
            }
            $context['providers'] = [['user_id'=>77,'name'=>'Test Doctor']];
            $ready = $appointments->prepare($drawerReturn)->create();
            $fields = postedFields($ready);
            check($fields['patient_id'] === '42' && $fields['return_to'] === 'patient/42'
                && $fields['appointment_date'] === '2027-05-07' && str_contains($ready, '"selectedTime":"10:15"')
                && !isset($fields['clinical_procedure_id']) && !str_contains($ready, 'unrelated'), 'drawer patient, source and time');
            $context['providers'] = [];
        }
        if (($argv[1] ?? '') === '--render' && ($argv[2] ?? '') === $locale) {
            echo $ready;
            exit;
        }
        $session->temp = [];
        check($appointments->prepare($drawerReturn)->create()->url === '/appointment/create', 'cleared session');
        $ordinaryDoctor = postedFields($users->prepare(['from'=>'hours'])->create(), '/users/store');
        $redirect = $users->prepare([], $invalid + $ordinaryDoctor)->store();
        check(preg_match('~^/users/create\?from=hours&retry=[a-f0-9]{32}$~D', $redirect->url), 'ordinary retry destination');
        parse_str(parse_url($redirect->url, PHP_URL_QUERY), $retryQuery);
        check(!str_contains($users->prepare(['from'=>'hours'])->create(), 'Retry &amp; test')
            && !str_contains($users->prepare(['from'=>'doctors'])->create(), 'Retry &amp; test')
            && !str_contains(serialize($session->temp), 'secret'), 'ordinary retry is private to the submitting tab');
        check(str_contains($users->prepare($retryQuery)->create(), 'Retry &amp; test'), 'ordinary retry recovers field');
        check($users->prepare([], $details + $ordinaryDoctor)->store()->url === '/settings?tab=hours', 'ordinary hours flow unchanged');

        $standard = $doctorRoles[0];
        $doctorRoles = [$doctorRoles[1]];
        $custom = $users->prepare(['from'=>'doctors'])->create();
        check(postedFields($custom, '/users/store')['role'] === '' && str_contains($custom, 'Senior'),
            'single nonstandard role requires a deliberate choice');
        $doctorRoles = [$standard];
        $sole = postedFields($users->prepare(['from'=>'doctors'])->create(), '/users/store');
        check($sole['role'] === '3', 'sole role on a fresh form');
        $doctorGrants[3] = [15=>1];
        $redirect = $users->prepare([], ['last_name'=>'Retained'] + $sole)->store();
        parse_str(parse_url($redirect->url, PHP_URL_QUERY), $retryQuery);
        $review = $users->prepare($retryQuery)->create();
        $reviewed = postedFields($review, '/users/store');
        check($reviewed['role'] === '' && $reviewed['last_name'] === 'Retained'
            && str_contains($review, '<select id="role" name="role" required')
            && str_contains($review, lang('UserRole.chooseRoleAgain')), 'sole doctor role requires renewed selection');
        $redirect = $users->prepare([], ['role'=>'3'] + $reviewed)->store();
        parse_str(parse_url($redirect->url, PHP_URL_QUERY), $retryQuery);
        check(postedFields($users->prepare($retryQuery)->create(), '/users/store')['role'] === '3', 'renewed choice survives validation');
    }
    echo "Appointment doctor setup passed $checks checks (EN/AR)\n";
}
