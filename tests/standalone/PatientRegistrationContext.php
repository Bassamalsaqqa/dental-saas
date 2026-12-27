<?php

declare(strict_types=1);

// Exercise the real controller and forms without booting CI or opening a database.
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}

namespace Config {
    final class Database
    {
        public static int $calls = 0;
        public int $transDepth = 0;
        public static bool $confirmed = true;
        public function transCommit(): bool { $this->transDepth = 0; return self::$confirmed; }
        public static function connect(): self { ++self::$calls; return new self(); }
        public function transStart(): bool { $this->transDepth = 1; return true; }
        public function transStatus(): bool { return true; }
        public function transRollback(): bool { $this->transDepth = 0; return true; }
    }
}

namespace App\Services {
    final class PlanGuard { public function assertQuota(...$args) {} }
}

namespace App\Controllers {
    class BaseController
    {
        public object $request;
        public object $response;
        protected function sanitizeInternalReturnTo($target, $allowed) { return $target; }
        protected function getClinicDateValidationRule() { return 'required|valid_date'; }
        protected function getCurrentUser() { return null; }
        protected function normalizePostedDateOnly($key) { return $this->request->getPost($key); }
        protected function redirectAfterWorkflow($path, ...$other) { return redirect()->to($path); }
        protected function validateData(...$args) { return true; }
        protected function hasPermission(...$args) { return true; }
        protected function view($name, $data) {
            extract($data);
            ob_start();
            require APPPATH . 'Views/' . $name . '.php';
            return ob_get_clean();
        }
        public function extend($name) {}
        public function section($name) {}
        public function endSection() {}
    }
}

namespace {
    use App\Libraries\StudioContext;
    use Config\Database;

    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    foreach (['Libraries/StudioContext', 'Libraries/PatientRegistrationKey', 'Libraries/FormRetry', 'Libraries/PatientProfileReview', 'Controllers/Patient'] as $file) {
        require APPPATH . $file . '.php';
    }

    require APPPATH.'Libraries/BookingPatient.php';
    require APPPATH.'Services/PatientIntake.php';
    function db_connect() {
        return new class {
            public function getFieldData($table) {
                return array_map(static fn($name) => (object)['name'=>$name, 'nullable'=>in_array($name, $GLOBALS['nullable'] ?? [], true)],
                    ['phone', 'date_of_birth', 'gender']);
            }
        };
    }
    require APPPATH.'Services/SettingsService.php';
    require APPPATH.'Libraries/PatientHistoryReturn.php';
    function verify(bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
    }
    function session($key = null) { return $key === null ? $GLOBALS['state'] : $GLOBALS['state']->get($key); }
    function redirect() {
        return new class {
            public string $path = '';
            public function to($path) { $this->path = $path; return $this; }
            public function with($key, $value) { session()->set($key, $value); return $this; }
        };
    }
    function helper($name) {}
    function has_permission(...$args) { return true; }
    function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function log_message(...$args) {}
    function config($name) { return (object)['expiration'=>7200]; }
    function csrf_hash() { return 'synthetic'; }
    function csrf_field() { return ''; }
    function asset_version($path) { return 1; }
    function base_url($path) { return $path; }
    function workflow_context_url($path, $return) { return $path; }
    function workflow_cancel($path, $return) { return $path; }
    function old($name, $fallback = null) { return session('_ci_old_input')['post'][$name] ?? $fallback; }
    function lang($key) { return $GLOBALS['labels'][substr($key, 7)] ?? $key; }
    function view($name, $data = []) {
        extract($data);
        ob_start();
        require APPPATH . 'Views/' . $name . '.php';
        return ob_get_clean();
    }
    function checkForm(string $html): void {
        verify(str_contains($html, 'name="registration_contract" value="issued"'), 'Missing issued-key contract');
        verify(preg_match('/name="registration_key" value="[a-f0-9]{32}"/', $html) === 1, 'Missing attempt key');
        verify(substr_count($html, 'name="rendered_context"') === 1, 'Expected one context field');
        verify(str_contains($html, 'type="hidden" name="rendered_context" value="' . StudioContext::marker() . '"'), 'Wrong field');
        verify(!str_contains($html, 'UnrelatedInput'), 'Imported unscoped input');
    }
    function checkActions(string $html, array $expected): void {
        preg_match_all('/<button\b[^>]*type="submit"[^>]*>/', $html, $buttons);
        verify(count($buttons[0]) === count($expected), 'Unexpected registration submit buttons');
        foreach ($expected as $index => $action) {
            $button = $buttons[0][$index];
            verify(str_contains($button, 'name="post_submit_action" value="' . $action . '"'), 'Expected ' . $action . ' at position ' . $index);
            verify(str_contains($button, $index === 0 ? 'button primary' : 'button secondary'), 'Primary action must submit first');
        }
    }

    $state = new class {
        public array $data = [];
        public array $temp = [];
        public function setTempdata($key, $value, $ttl) { $this->temp[$key] = $value; }
        public function getTempdata($key) { return $this->temp[$key] ?? null; }
        public function removeTempdata($key) { unset($this->temp[$key]); }
        public function getTempKeys() { return array_keys($this->temp); }
        public function get($key) { return $this->data[$key] ?? null; }
        public function set($key, $value) { $this->data[$key] = $value; }
        public function remove($key) { unset($this->data[$key]); }
    };
    $patient = new class extends App\Controllers\Patient {
        public function lastRecord() { return end($this->patientModel->records); }
        public function writes() { return [count($this->patientModel->records), $this->patientModel->audits]; }
        public function __construct() {
            $this->activityLogger = $this->patientModel = new class {
                public array $records = [];
                public int $audits = 0;
                public function setValidationRule($field, $rule) { verify(str_starts_with($rule, 'permit_empty|'), 'wrong optional rule'); }
                public function insert($row) { $this->records[] = $row; return true; }
                public function getInsertID() { return count($this->records); }
                public function logPatientActivity(...$data) { ++$this->audits; return true; }
                public function findByClinic($clinic, $id) { return $this->records[$id - 1] ?? null; }
                public function emailExistsInClinic($email, $clinic) { return $email === 'taken@example.test'; }
                public function activePhoneInClinic($clinic, $phone) { return true; }
            };
            $this->request = new class {
                public bool $ajax = false;
                public ?string $header = null;
                public array $post = [];
                public function hasHeader($key) { return $key === 'X-Studio-Context' && $this->header !== null; }
                public function getHeaderLine($key) { return $this->header; }
                public function isAJAX() { return $this->ajax; }
                public string $search = '';
                public ?string $retry = null;
                public function getGet($key) { return match ($key) { 'q'=>$this->search, 'retry'=>$this->retry, default=>'appointment/create' }; }
                public function getLocale() { return $GLOBALS['locale']; }
                public function getPost($key = null) { return $key === null ? $this->post : ($this->post[$key] ?? null); }
            };
            $this->response = new class {
                public int $status = 200;
                public function setContentType($type) { return $this; }
                public function setStatusCode($status) { $this->status = $status; return $this; }
                public function setJSON($data) { return [$this->status, $data]; }
            };
        }
    };
    $request = $patient->request;
    $base = ['user_id'=>10, 'active_clinic_id'=>11, 'active_clinic_membership_id'=>12,
        '_ci_old_input'=>['post'=>['first_name'=>'UnrelatedInput']]];
    $fields = ['first_name'=>'PrivateIntake', 'phone'=>'0598123456', 'review_phone'=>'1',
        'alert_diabetes'=>'1', 'alert_diabetes_details'=>'PrivateDetail', 'return_to'=>'appointment/create'];
    foreach (['en', 'ar'] as $locale) {
        $labels = require APPPATH . "Language/$locale/Studio.php";
        $message = $labels['patientIntakeDenied'];
        verify($message !== '' && ($locale === 'ar') === (bool) preg_match('/\p{Arabic}/u', $message), 'Missing translation');
        $state->data = $base;
        $request->retry = null;
        $current = StudioContext::marker();
        $html = $patient->create();
        checkForm($html);
        verify(!str_contains($html, 'name="no_phone"'), 'Legacy schema offered unavailable controls');
        $GLOBALS['nullable'] = ['phone', 'date_of_birth'];
        verify(!str_contains($patient->create(), 'name="short_intake"'), 'Partial schema accepted');
        $GLOBALS['nullable'][] = 'gender';
        $short = $patient->create();
        $quick = view('patient/partials/studio_intake_dialog', ['studioIcon'=>static fn($icon)=>'', 'fromBooking'=>false]);
        checkForm($quick);
        verify(substr_count($quick, 'name="no_phone"') === 1 && substr_count($quick, 'name="registration_key"') === 1,
            'Quick-create did not reuse the issued optional intake form');
        foreach ([$html, $short, $quick] as $intake) {
            verify(substr_count($intake, '<h2><button type="button" id="optionalEnabled"') === 1, 'One named disclosure heading');
            verify(str_contains($intake, 'aria-controls="optionalSection"') && str_contains($intake, 'id="medical-alerts-title"'),
                'Intake disclosure must retain medical alerts');
        }
        verify(str_contains($short, 'name="no_phone"') && str_contains($short, 'name="short_intake"'), 'Missing phone choice');
        verify(strpos($short, 'id="optionalSection"') < strpos($short, 'id="date_of_birth"'), 'Birth date should be optional');
        verify(!preg_match('/<(input|select) id="(gender|date_of_birth|phone)"[^>]* required/', $short), 'Short intake still requires optional details');
        $GLOBALS['nullable'] = [];
        verify(!str_contains($html, 'data-recovered'), 'New registration marked as recovered');
        checkActions($html, ['save_and_book', 'save_only']);
        foreach ([false, true] as $fromBooking) {
            $dialog = view('patient/partials/studio_intake_dialog', ['studioIcon'=>static fn($icon)=>'', 'fromBooking'=>$fromBooking]);
            checkForm($dialog);
            verify(str_contains($dialog, 'data-denied="' . esc($message) . '"'), 'Dialog recovery missing');
            checkActions($dialog, $fromBooking ? ['save_only'] : ['save_and_book', 'save_only']);
        }

        $request->ajax = true;
        foreach ([[null, $current], [$current, null], [$current, $current]] as [$field, $header]) {
            $request->post = $field === null ? [] : ['rendered_context'=>$field];
            $request->header = $header;
            verify(StudioContext::matchesSubmission($request), 'Valid quick intake blocked');
        }
        $before = Database::$calls;
        foreach ([
            ['active_clinic_id'=>21], ['active_clinic_membership_id'=>22], ['user_id'=>20],
            ['is_impersonating'=>true, 'impersonated_clinic_id'=>11], ['global_mode'=>true],
        ] as $switch) {
            $state->data = $switch + $base;
            $new = StudioContext::marker();
            foreach ([
                [false, $current, null], [false, null, null], [false, null, $new],
                [true, null, null], [true, null, $current], [true, $current, $new], [true, $new, $current],
                [true, '', $new], [true, [$new], $new], [true, $current, null],
            ] as [$ajax, $field, $header]) {
                foreach (['save_only', 'save_and_book'] as $action) {
                    $state->data = $switch + $base;
                    $request->ajax = $ajax;
                    $request->header = $header;
                    $request->post = $fields + ['post_submit_action'=>$action, 'confirm_shared_phone'=>$fields['phone']];
                    if ($field !== null) $request->post['rendered_context'] = $field;
                    $state->temp = [];
                    try {
                        $response = $patient->store();
                    } catch (CodeIgniter\Exceptions\PageNotFoundException $denied) {
                        verify(!$ajax && !empty($switch['global_mode']) && !$state->temp, 'Unexpected form denial');
                        verify(Database::$calls === $before, 'Global mode reached transaction');
                        continue;
                    }
                    if ($ajax) {
                        verify($response === [403, ['success'=>false, 'code'=>'tenant_context_changed', 'message'=>$message]], 'Wrong AJAX denial');
                    } else {
                        verify(preg_match('/^patient\/create\?retry=([a-f0-9]{32})$/D', $response->path, $found) === 1, 'Unsafe redirect');
                        $request->retry = $found[1];
                        $html = $patient->create();
                        checkForm($html);
                        verify(str_contains($html, $message), 'Missing rejection message');
                    }
                    verify($state->data === $switch + $base, 'Global registration feedback leaked');
                    verify(!str_contains(serialize($state->temp), 'Private') && !str_contains(serialize($state->temp), $fields['phone']), 'Stale intake retained');
                    verify(Database::$calls === $before, 'Stale intake reached transaction');
                }
            }
        }

        $request->ajax = false;
        $request->header = null;
        foreach (['email' => 'save_and_book', 'confirm_shared_phone' => 'save_only'] as $error => $action) {
            $state->data = $base;
            $request->post = $fields + ['rendered_context'=>$current, 'email'=>$error === 'email' ? 'taken@example.test' : '',
                'post_submit_action'=>$action, 'source_modal'=>'patient_quick_create', 'unknown'=>'DiscardMe'];
            $state->temp = [];
            $result = $patient->store();
            verify(preg_match('/^patient\/create\?retry=([a-f0-9]{32})$/D', $result->path, $match) === 1, 'Missing targeted retry');
            verify(isset(array_values($state->temp)[0]['errors'][$error]), 'Review was skipped');
            verify(!str_contains(serialize($state->temp), 'DiscardMe') && $state->data === $base, 'Unscoped retry');
            $request->retry = null;
            foreach ([$patient->create(), view('patient/partials/studio_intake_dialog', ['studioIcon'=>static fn($icon)=>'', 'fromBooking'=>false])] as $html) {
                checkForm($html);
                verify(!str_contains($html, 'Private'), 'Unrelated form consumed intake');
            }
            $request->retry = $match[1];
            $state->set('active_clinic_membership_id', 42);
            try {
                $patient->create();
                throw new RuntimeException('Stale draft restored');
            } catch (CodeIgniter\Exceptions\PageNotFoundException $expected) {}
            $state->data = $base;
            $html = $patient->create();
            checkForm($html);
            verify(str_contains($html, 'PrivateIntake') && str_contains($html, 'PrivateDetail'), 'Lost valid retry');
            checkActions($html, $action === 'save_only' ? ['save_only', 'save_and_book'] : ['save_and_book', 'save_only']);
            verify(str_contains($html, 'data-unsaved-form data-recovered'), 'Recovered work must warn before leaving');
            try {
                $patient->create();
                throw new RuntimeException('Single-use retry reopened');
            } catch (CodeIgniter\Exceptions\PageNotFoundException $expected) {}
        }

        // Unchecked alerts ('0') must not expand optional details, and summary errors follow visible order (phone first).
        $state->data = $base;
        $request->retry = App\Libraries\FormRetry::issue($state, 'patient/create', [
            'draft' => ['alert_diabetes' => '0'],
            'errors' => ['first_name' => 'First', 'phone' => 'Phone'],
            'locale' => $locale,
        ]);
        $uncheckedHtml = $patient->create();
        verify(str_contains($uncheckedHtml, 'id="optionalEnabled" class="button secondary" aria-expanded="false"'), 'Unchecked alert_diabetes=0 expanded optionalSection');
        $phonePos = strpos($uncheckedHtml, 'href="#phone"');
        $firstPos = strpos($uncheckedHtml, 'href="#first_name"');
        verify($phonePos !== false && $firstPos !== false && $phonePos < $firstPos, 'Summary error links did not follow phone-first visible order');
        $request->retry = null;
    }
    $request->search = '٠٥٩٨١٢٣٤٥٦';
    $url = $patient->search()->path;
    verify(preg_match('/^patient\?list_ref=([a-f0-9]{32})$/D', $url, $match) === 1, 'Lookup leaked search term');
    verify(App\Libraries\PatientHistoryReturn::restoreDirectory($state, $match[1])['search'] === $request->search, 'Search lost');
    $state->set('active_clinic_id', 23);
    verify(App\Libraries\PatientHistoryReturn::restoreDirectory($state, $match[1]) === null, 'Other clinic restored search');
    $state->data = $base;
    $request->post = [
        'rendered_context'=>StudioContext::marker(), 'registration_key'=>str_repeat('a', 32),
        'confirm_shared_phone'=>$fields['phone'], 'post_submit_action'=>'save_and_book',
        'return_to'=>'appointment/create?date=2026-12-27&patient_id=400&examination_id=41&provider_user_id=12',
        'date_of_birth'=>'1990-03-12', 'last_name'=>'Example', 'gender'=>'female',
    ] + $fields;
    $request->ajax = true;
    $request->header = null;
    $request->post['registration_contract'] = 'issued';
    verify($patient->store()[0] === 409 && $patient->writes() === [0,0], 'Unknown key created a patient');
    unset($request->post['registration_key']);
    verify($patient->store()[0] === 409 && $patient->writes() === [0,0], 'Missing issued key accepted');
    $request->retry = null;
    $request->ajax = false;
    preg_match('/name="registration_key" value="([a-f0-9]{32})"/', $patient->create(), $issued);
    $request->post['registration_key'] = $issued[1];
    $original = $request->post;
    $expected = 'appointment/create?patient_id=1&return_to=patient/1&date=2026-12-27&provider_user_id=12';
    verify($patient->store()->path === $expected, 'Booking preferences lost or other patient retained');
    verify($patient->store()->path === $expected && $patient->writes() === [1,1], 'Retry duplicated registration');
    $request->ajax = true;
    $patient->response->status = 200;
    $result = $patient->store()[1];
    verify($result['patient_id'] === 1 && $result['message'] === $labels['patientCreatedInPlace'], 'Dialog recovery or translated message lost');
    $request->post['first_name'] = 'Sibling';
    verify($patient->store()[0] === 409 && $patient->writes() === [1,1], 'Changed replay registered a sibling');
    $request->post['registration_key'] = $result['registration_key'];
    $patient->response->status = 200;
    verify($patient->store()[1]['patient_id'] === 2 && $patient->writes() === [2,2], 'Shared phone was merged');
    Database::$confirmed = false;
    $request->post['registration_key'] = App\Libraries\PatientRegistrationKey::issue();
    verify($patient->store()[1]['uncertain'] === true, 'Commit failure not surfaced');
    verify($patient->store()[0] === 409 && $patient->writes() === [3,3], 'Unconfirmed insert was repeated');
    verify(!str_contains(serialize(session('patient_registrations')), 'Sibling'), 'Patient fields stored in retry index');
    Database::$confirmed = true;
    for ($i = 0; $i < 64; ++$i) {
        $request->post['registration_key'] = App\Libraries\PatientRegistrationKey::issue();
        verify($patient->store()[1]['patient_id'] === $i + 4, 'Distinct registration blocked');
    }
    $request->post = $original;
    verify(!isset(session('patient_registrations')[$issued[1]]), 'Replay fixture did not evict original');
    verify($patient->store()[0] === 409 && $patient->writes() === [67,67], 'Eviction allowed duplicate');
    $request->post['registration_key'] = App\Libraries\PatientRegistrationKey::issue();
    $state->set('active_clinic_membership_id', 42);
    $request->post['rendered_context'] = StudioContext::marker();
    verify($patient->store()[0] === 409, 'Another membership used issued key');
    $state->data = $base;
    $state->temp = [];
    $request->post['rendered_context'] = StudioContext::marker();
    verify($patient->store()[0] === 409 && $patient->writes() === [67,67], 'Expired key accepted');
    $request->post = $original;
    verify($patient->store()[0] === 409 && $patient->writes() === [67,67], 'Lost session allowed duplicate');
    unset($request->post['registration_contract'], $request->post['registration_key']);
    verify($patient->store()[1]['patient_id'] === 68, 'Legacy keyless submission blocked');
    $GLOBALS['nullable'] = ['phone', 'date_of_birth', 'gender'];
    $request->post = ['short_intake'=>'1', 'registration_contract'=>'issued',
        'registration_key'=>App\Libraries\PatientRegistrationKey::issue(), 'rendered_context'=>StudioContext::marker(),
        'first_name'=>'Synthetic', 'last_name'=>'Example', 'phone'=>'', 'no_phone'=>'1'];
    verify($patient->store()[1]['patient_id'] === 69, 'No-phone save failed');
    $saved = $patient->lastRecord();
    foreach ($GLOBALS['nullable'] as $key) {
        verify(array_key_exists($key, $saved) && $saved[$key] === null, 'Fabricated patient data');
    }
    verify($patient->store()[1]['patient_id'] === 69 && $patient->writes() === [69,69], 'No-phone retry duplicated patient');
    unset($request->post['no_phone']);
    verify($patient->store()[0] === 409, 'No-phone choice omitted from retry identity');
    verify(!in_array('phone', App\Services\PatientIntake::optionalFields(['phone'=>'']), true), 'Blank phone accepted implicitly');
    verify(!in_array('phone', App\Services\PatientIntake::optionalFields(['no_phone'=>'1','phone'=>'bad']), true), 'Malformed phone skipped validation');
    verify(App\Services\PatientIntake::optionalFields([], ['phone'=>'0590000000','gender'=>'female','date_of_birth'=>null]) === ['date_of_birth'], 'Edit could clear known fields');
    $request->post['registration_key'] = App\Libraries\PatientRegistrationKey::issue();
    $request->post['no_phone'] = '1';
    $request->post['booking_only'] = '1';
    $patient->response->status = 200;
    $staged = $patient->store()[1];
    verify(isset($staged['pending_patient']) && !isset($staged['patient_id']) && $patient->writes() === [69,69],
        'Intake saved a patient before slot confirmation');
    $pending = App\Libraries\BookingPatient::fromSession($staged['pending_patient']);
    verify($pending && $pending->fields['first_name'] === 'Synthetic', 'Lost pending registration');
    verify($patient->store()[0] === 409, 'Issued another draft on stale repeat');
    $pending->consume();
    verify(!App\Libraries\BookingPatient::fromSession($staged['pending_patient']), 'Consumed draft still accessible');
    echo "Patient registration context checks passed (EN/AR).\n";
}
