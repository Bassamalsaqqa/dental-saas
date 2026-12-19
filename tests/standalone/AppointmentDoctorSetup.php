<?php
// No bootstrap, network, database or files written. Exercise the production controllers
// and presenters with synthetic, in-memory substitutions for each external dependency.
namespace App\Services {
    class AppointmentSchedulingService {
        public array $saved = [];
        function createForClinic($clinic, $data, $actor, $source) {
            check([$clinic, $actor, $source] === [4, 9, 'session'], 'authorized scheduling writer');
            if ($GLOBALS['rejectBooking']) return ['success'=>false, 'message'=>'Slot unavailable'];
            $this->saved[] = $data;
            return ['success'=>true];
        }
    }
    class ProviderDirectoryService {
        public static function isDoctorRole($slug) { return in_array($slug, ['doctor','senior_doctor'], true); }
        function getBookingContext($id) { return $GLOBALS['context']; }
        function findBookable($clinic, $id) { return in_array($id, array_column($GLOBALS['context']['providers'], 'user_id'), true); }
    }
    class ClinicMembershipService {
        public function createMemberWithIdentity($clinic, $data, $role, $actor, $withoutLogin) {
            check([$clinic, $actor, $role, $data['doctor_only'], $withoutLogin] === [4, 9, 3, true, true], 'doctor without login');
            if ($GLOBALS['rejectDoctor']) return ['success'=>false, 'message'=>'Check doctor'];
            $GLOBALS['context']['providers'][] = ['user_id'=>77, 'name'=>'Test Doctor'];
            return ['user_id'=>77, 'success'=>true, 'message'=>'OK'];
        }
    }
}
namespace App\Models {
    class RoleModel {
        function getAssignableRolesForClinic() { return [['id'=>3, 'slug'=>'doctor', 'name'=>'Doctor'], ['id'=>8, 'slug'=>'senior_doctor', 'name'=>'Senior']]; }
    }
}
namespace Config { class Services { static function validation() {} } }
namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController {
        protected $request, $ionAuth, $validator;
        function prepare($query = [], $post = []) {
            $GLOBALS['posted'] = $post;
            $this->ionAuth = new class { function getUserId() { return session('user_id'); } };
            $this->validator = new class {
                public $errors;
                function getErrors() { return $this->errors; }
            };
            $this->request = new class($query, $post) {
                function __construct(public $query, public $post) {}
                function getGet($key = null) { return $key === null ? $this->query : ($this->query[$key] ?? null); }
                function getPost($key) { return is_array($key) ? array_intersect_key($this->post, array_flip($key)) : ($this->post[$key] ?? null); }
                function isAJAX() { return false; }
            };
            return $this;
        }
        function normalizeDateOnly($value) { return $value; }
        function normalizePostedDateOnly($field) { return $this->request->getPost($field); }
        function sanitizeInternalReturnTo($value) { return preg_match('~^(appointment|patient/)~', (string) $value) ? $value : null; }
        function getCurrentUser() { return (object) ['id'=>session('user_id')]; }
        function validate($rules) {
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
        function view($path, $data) { return view($path, $data); }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2).'/app/');
    foreach (['Controllers/Appointment','Controllers/Users','Libraries/ProviderDisplayLabel',
        'Libraries/DirectoryReturn','Libraries/PatientHistoryReturn','Libraries/BookingDraft','Services/ClinicSchedulingSettings'] as $path) require APPPATH.$path.'.php';
    set_error_handler(static fn($code, $text) => throw new ErrorException($text));
    $checks = 0;
    function check($value, $message) {
        if (!$value) throw new RuntimeException($message);
        $GLOBALS['checks']++;
    }
    function session($key = null) { return $key === null ? $GLOBALS['session'] : $GLOBALS['session']->get($key); }
    function redirect() { return new class {
        public $url;
        function to($target) { $this->url = $target; return $this; }
        function back() { return $this->to('/previous'); }
        function withInput() { session()->data['_ci_old_input']['post'] = $GLOBALS['posted']; return $this; }
        function with($key, $value) { session()->data[$key] = $value; return $this; }
    }; }
    function base_url($path) { return '/'.$path; }
    function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
    function old($key, $default = null) { return session('_ci_old_input')['post'][$key] ?? $default; }
    function has_permission($module, $action) {
        return in_array($module, ['users','settings','appointments','patients'], true)
            && !in_array($GLOBALS['denied'], [$module, "$module.$action"], true);
    }
    function workflow_cancel($path, $return) { return base_url($return ?: $path); }
    function workflow_back($path, $return) { return workflow_cancel($path, $return); }
    function workflow_context_url($path, $return) { return base_url($path.'?return_to='.$return); }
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
    function setupQuery($html) {
        check(preg_match('~href="/users/create\?from=hours&amp;resume_booking=([a-f0-9]{48})"~', $html, $m), 'opaque doctor setup link');
        return ['from'=>'hours', 'resume_booking'=>$m[1]];
    }
    function checkAgainQuery($html) {
        check(preg_match('~href="/appointment/create\?resume_booking=([a-f0-9]{48})"~', $html, $m), 'opaque refresh link');
        return ['resume_booking'=>$m[1]];
    }
    function postedFields($html) {
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NONET);
        $xpath = new DOMXPath($doc);
        $form = '//form[@action="/appointment/store"]';
        $fields = [];
        foreach ($xpath->query("$form//input[@name] | $form//select[@name] | $form//textarea[@name]") as $node) {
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
        function saved() { return $this->schedulingService->saved; }
    };
    $users = new class extends App\Controllers\Users {
        function __construct() {
            $this->permissionService = new class {
                function hasPermission($id,$module,$action) { return has_permission($module,$action); }
            };
        }
    };
    foreach (['en','ar'] as $locale) {
        $denied = '';
        $rejectBooking = $rejectDoctor = false;
        $session = new class {
            public $data = ['active_clinic_id'=>4, 'user_id'=>9], $temp = [], $now = 0;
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
        check(preg_match('~^/appointment/create\?resume_booking=([a-f0-9]{48})$~D', $failed->url, $m), 'rejected booking has a private retry URL');
        $setup = setupQuery($appointments->prepare(['resume_booking'=>$m[1]])->create());
        $session->data['_ci_old_input']['post'] = [
            'patient_id'=>'99','clinical_procedure_id'=>'98','examination_id'=>'97','return_to'=>'patient/99',
            'first_name'=>'unrelated', 'last_name'=>'unrelated', 'phone'=>'0000000000','email'=>'unrelated@example.test',
            'with_login'=>'1', 'role'=>'8', 'notes'=>'unrelated', 'appointment_time'=>'09:12', 'room_id'=>'98',
        ];
        $session->data['errors'] = ['first_name'=>'unrelated'];
        $session->data['error'] = 'unrelated';
        $dialog = setupQuery(view('appointment/partials/studio_booking_fields', ['booking_context'=>$context,
            'requested_date'=>'2027-05-09', 'bookingReturn'=>'appointments?date=2027-05-09']));
        check($setup !== $dialog && !str_contains(serialize($session->temp), 'unrelated'), 'independent allowlisted drafts');
        $html = $users->prepare($setup)->create();
        check(str_contains($html, 'name="resume_booking" value="'.$setup['resume_booking'].'"')
            && str_contains($html, 'data-login-fields hidden') && !str_contains($html, 'Private') && !str_contains($html, 'Patient')
            && !str_contains($html, 'unrelated') && !str_contains($html, '0000000000') && !str_contains($html, 'value="8" selected'),
            'setup carries no booking or patient details');
        check(substr_count($html, '/appointment/create?resume_booking='.$setup['resume_booking']) === 2, 'back and cancel');
        $post = $setup + ['first_name'=>'Test','last_name'=>'Doctor','role'=>'3','return_to'=>'https://invalid.test'];
        foreach (['active_clinic_id'=>8, 'user_id'=>7, 'is_impersonating'=>true, 'global_mode'=>true] as $field=>$value) {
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
        $invalid = $setup + ['first_name'=>'', 'last_name'=>'Retry & test', 'phone'=>'1234567890', 'role'=>'8',
            'with_login'=>'1', 'email'=>'doctor@example.test', 'password'=>'secret1', 'password_confirm'=>'secret2', 'notes'=>'unrelated'];
        check($users->prepare([], $invalid)->store()->url === '/users/create?'.http_build_query($setup), 'retry the same setup');
        $retry = $users->prepare($setup)->create();
        foreach (['Retry &amp; test','1234567890','value="8" selected','data-doctor-login checked',
            'doctor@example.test','Check name','aria-invalid="true"'] as $fragment) {
            check(str_contains($retry, $fragment), "doctor retry $fragment");
        }
        check(!preg_match('/secret[12]|unrelated/', serialize($session->temp).$retry), 'no passwords or unrelated fields');
        check(!str_contains($users->prepare($dialog)->create(), 'Retry'), 'another tab cannot recover this doctor');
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
        foreach (['Test Patient', '2027-05-03', '"selectedTime":"10:15"', 'value="45" selected',
            'value="32" selected','value="77" selected','value="cleaning" selected','Private &lt;note&gt; &amp; text'] as $fragment) {
            check(str_contains($html, $fragment), "restored $fragment");
        }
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
        $form['notes'] = 'Edited & retained';
        $failed = $appointments->prepare([], $form + ['password'=>'unrelated'])->store();
        check($failed->url === $redirect
            && !str_contains(serialize($session->temp), 'unrelated'), 'rejected save has an independent, allowlisted retry');
        $again = $appointments->prepare($return)->create();
        check(str_contains($again, 'Test Patient') && str_contains($again, 'Edited &amp; retained')
            && str_contains($again, 'Select a time') && postedFields($again) === $form, 'booking validation preserves current edits');
        $form['appointment_time'] = '10:45';
        $form['notes'] = '';
        $rejectBooking = true;
        $appointments->prepare([], $form)->store();
        $again = $appointments->prepare($return)->create();
        check(str_contains($again, 'Slot unavailable') && str_contains($again, '"selectedTime":"10:45"')
            && postedFields($again)['notes'] === '', 'writer rejection keeps cleared notes');
        $rejectBooking = false;
        $saved = count($appointments->saved());
        check($appointments->prepare([], $form)->store()->url === '/'.$page['return_to'], 'save returns to source');
        check($appointments->prepare($return)->create()->url === '/appointment/create'
            && $appointments->prepare([], $form)->store()->url === '/appointment/create'
            && count($appointments->saved()) === $saved + 1, 'successful booking consumes return');
        $html = $appointments->prepare($dialog)->create();
        check(str_contains($html, '2027-05-09') && !str_contains($html, 'Private') && str_contains($html, 'data-booking-patient')
            && !isset(postedFields($html)['clinical_procedure_id']) && !isset(postedFields($html)['examination_id'])
            && !str_contains($html, 'unrelated'), 'unlinked dialog keeps intake and no hidden links');
        check($users->prepare($dialog)->create()->url === '/appointment/create', 'cancel consumes setup');
        check(count($context['providers']) === 1, 'exactly one doctor');

        // A booking failed after the last room was retired. A different tab had a
        // procedure for this patient. Neither that URL nor old input is a draft.
        $context['rooms'] = [];
        $appointments->prepare($page)->create();
        $ordinary = array_diff_key($page, array_flip(['clinical_procedure_id','examination_id','return_to']))
            + ['provider_user_id'=>'77', 'return_to'=>'patient/42?tab=appointments&history_ref='.str_repeat('a', 32), 'notes'=>'Check <room>'];
        $rejectBooking = true;
        $failed = $appointments->prepare([], $ordinary)->store();
        $rejectBooking = false;
        check(preg_match('~^/appointment/create\?resume_booking=([a-f0-9]{48})$~D', $failed->url, $m), 'drawer rejected to own draft');
        $retryQuery = checkAgainQuery($appointments->prepare(['resume_booking'=>$m[1]] + $page)->create());
        $context['rooms'] = [['id'=>33,'name'=>'Replacement']];
        $ready = $appointments->prepare($retryQuery)->create();
        $retryFields = postedFields($ready);
        check(!isset($retryFields['clinical_procedure_id']) && !isset($retryFields['examination_id'])
            && $retryFields['room_id'] === '33' && $retryFields['duration'] === '45'
            && $retryFields['appointment_type'] === 'cleaning' && $retryFields['notes'] === 'Check <room>'
            && $retryFields['appointment_date'] === $ordinary['appointment_date']
            && str_contains($ready, '"selectedTime":"10:15"'), 'no cross-tab procedure on drawer retry');
        $retryFields['appointment_time'] = '10:15';
        check($appointments->prepare([], $retryFields)->store()->url === '/'.$ordinary['return_to'], 'return to filtered appointments tab');
        $writes = $appointments->saved();
        check(empty(end($writes)['clinical_procedure_id']), 'ordinary booking never schedules another tab’s procedure');

        $context['providers'] = $context['rooms'] = [];
        $both = setupQuery($appointments->prepare($page)->create());
        $redirect = $users->prepare([], $both + $post)->store()->url;
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $denied = 'settings.edit';
        $waiting = $appointments->prepare($query)->create();
        check(!str_contains($waiting, 'users/create') && !str_contains($waiting, 'setting-room-name-new')
            && str_contains($waiting, lang('DoctorScheduling.askManager')) && checkAgainQuery($waiting) === $query, 'another manager adds room');
        $context['rooms'] = [['id'=>31, 'name'=>'One']];
        $ready = $appointments->prepare($query)->create();
        check(str_contains($ready, 'Test Patient') && str_contains($ready, '"selectedTime":"10:15"')
            && postedFields($ready)['room_id'] === '31', 'stale room replaced by sole eligible option');
        $context['rooms'][] = ['id'=>33, 'name'=>'Three'];
        check(postedFields($appointments->prepare($query)->create())['room_id'] === '', 'multiple rooms require a fresh choice');

        $denied = '';
        $context['rooms'] = [];
        $waiting = $appointments->prepare(['provider_user_id'=>'77'] + $page)->create();
        check(str_contains($waiting, 'target="_blank" rel="noopener noreferrer"') && !str_contains($waiting, 'users/create'), 'room first');
        $room = checkAgainQuery($waiting);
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
                $redirect = $users->prepare([], setupQuery($drawer) + $post)->store()->url;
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
        $regular = array_diff_key($invalid, $return);
        $users->prepare([], $regular)->store();
        check(str_contains($users->prepare(['from'=>'hours'])->create(), 'Retry &amp; test')
            && !str_contains($users->prepare(['from'=>'doctors'])->create(), 'Retry &amp; test')
            && !str_contains(serialize($session->data['doctor_retry']), 'secret'), 'ordinary retry is source-scoped');
        check($users->prepare([], array_diff_key($post, $return))->store()->url === '/settings?tab=hours', 'ordinary hours flow unchanged');
    }
    echo "Appointment doctor setup passed $checks checks (EN/AR)\n";
}
