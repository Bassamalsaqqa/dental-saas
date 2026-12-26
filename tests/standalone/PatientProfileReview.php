<?php
// Offline synthetic controller, retry and form checks. No framework bootstrap or database.
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}

namespace App\Services {
    final class PatientWriteLock
    {
        public static function run(object $store, int $clinic, int $id, callable $write)
        {
            \checkProfile([$clinic, $id] === [7, 15], 'Wrong lock owner');
            $store->locked = true;
            // A second operator saves after validation, just before we acquire the lock.
            $store->row = $store->winner + $store->row;
            $store->winner = [];
            try {
                return $write();
            } finally {
                $store->locked = false;
            }
        }
    }
}

namespace App\Controllers {
    class BaseController
    {
        public object $request;
        public ?string $languageRetry;
        protected object $validator;
        protected function sanitizeInternalReturnTo($target, $allowed) { return $target; }
        protected function reviewedRecordRevision() { return $this->request->getPost('record_revision') ?? ''; }
        protected function getClinicDateValidationRule() { return 'required|valid_date'; }
        protected function normalizePostedDateOnly($name) { return $this->request->getPost($name); }
        protected function validateData($data, $rules, $messages) {
            $this->validator = new class {
                public function getErrors() { return ['phone'=>lang('UI.patientValidationPhoneFormat')]; }
            };
            return (bool) preg_match('/^[0-9]{9,15}$/D', $data['phone']);
        }
        protected function redirectAfterWorkflow($path) { return redirect()->to($path); }
        protected function view($name, $data) {
            $this->languageRetry = $data['languageRetry'] ?? null;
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
    use App\Libraries\PatientProfileReview;

    define('APPPATH', __DIR__.'/../../app/');
    require_once APPPATH.'Libraries/StudioContext.php';
    foreach (['Libraries/RecordChanged', 'Libraries/RecordRevision', 'Libraries/FormRetry',
        'Libraries/PatientProfileReview', 'Services/PatientAlertsChanged', 'Services/PatientIntake', 'Services/SettingsService', 'Controllers/Patient'] as $class) {
        require APPPATH.$class.'.php';
    }

    function checkProfile(bool $ok, string $why): void {
        if (!$ok) throw new RuntimeException($why);
    }
    function session($key = null) { return $key === null ? $GLOBALS['state'] : $GLOBALS['state']->get($key); }
    function redirect() {
        return new class {
            public string $path;
            public function to($path) { $this->path = $path; return $this; }
            public function with($key, $value) { session()->set($key, $value); return $this; }
        };
    }
    function helper($name) {}
    function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function base_url($path) { return $path; }
    function asset_version($path) { return '1'; }
    function csrf_field() { return ''; }
    function workflow_cancel($path, $return) { return $return; }
    function old($key) { throw new RuntimeException('Unscoped old input read for '.$key); }
    function lang($key) {
        [$group, $item] = explode('.', $key);
        return $GLOBALS['labels'][$group][$item] ?? $key;
    }
    function view($name, $data = []) {
        extract($data);
        ob_start();
        require APPPATH.'Views/'.$name.'.php';
        return ob_get_clean();
    }
    function hiddenReview($html, $name) {
        checkProfile(preg_match('/name="'.$name.'" value="([0-9a-f]{64})"/', $html, $m) === 1, 'Missing '.$name);
        return $m[1];
    }

    $original = [
        'clinic_id'=>7, 'id'=>15, 'patient_id'=>'TEST15', 'first_name'=>'Test', 'last_name'=>'Patient',
        'phone'=>'0591234567', 'email'=>'test@example.test', 'date_of_birth'=>'1990-01-01', 'gender'=>'other',
        'city'=>'Test city', 'notes'=>"original\nnotes", 'alert_diabetes'=>1, 'alert_diabetes_details'=>'current',
        'medical_history'=>'earlier history', 'allergies'=>'earlier allergy', 'insurance_number'=>'original',
    ];
    $revision = PatientProfileReview::revision($original);
    foreach (['clinic_id','id','patient_id','first_name','last_name','phone','email','date_of_birth','gender','city','notes'] as $key) {
        checkProfile($revision !== PatientProfileReview::revision([$key=>'different'] + $original), 'Missed '.$key);
    }
    $independent = ['creator_first_name'=>'Staff','updated_at'=>'later','medical_history'=>'other',
        'alert_diabetes'=>0,'insurance_number'=>'other','wa_number'=>'other','stopped'=>1];
    checkProfile($revision === PatientProfileReview::revision($independent + array_reverse($original)), 'Unrelated change blocked drawer');

    function switchLanguage(string $locale): void {
        $GLOBALS['locale'] = $locale;
        foreach (['UI','Studio','PatientProfile'] as $group) {
            $GLOBALS['labels'][$group] = require APPPATH."Language/$locale/$group.php";
        }
    }
    foreach (['en', 'ar'] as $initialLocale) {
        switchLanguage($initialLocale);
        $state = new class {
            private array $data = ['active_clinic_id'=>7, 'user_id'=>10];
            private array $temp = [];
            public function get($name) { return $this->data[$name] ?? null; }
            public function set($name, $value) { $this->data[$name] = $value; }
            public function getTempKeys() { return array_keys($this->temp); }
            public function getTempdata($key) { return $this->temp[$key] ?? null; }
            public function setTempdata($key, $value, $ttl) { $this->temp[$key] = $value; }
            public function removeTempdata($key) { unset($this->temp[$key]); }
        };
        $store = new class {
            public bool $locked = false;
            public array $row, $winner = [], $writes = [];
            public int $logs = 0;
            public function __get($key) { return $this; }
            public function findByClinic($clinic, $id) { return $this->row; }
            public function emailExistsInClinic($email) { return $email === 'taken@example.test'; }
            public function where($field, $clinic) {
                checkProfile($this->locked && $field === 'clinic_id' && $clinic === 7, 'Unscoped update');
                return $this;
            }
            public function update($id, $data) {
                $this->writes[] = $data;
                $this->row = $data + $this->row;
                return true;
            }
            public function logPatientActivity() { ++$this->logs; return $this->locked; }
        };
        $store->row = $original;
        $controller = new class($store) extends App\Controllers\Patient {
            public function __construct($store) {
                $this->patientModel = $this->activityLogger = $store;
                $this->request = new class {
                    public array $post = [], $query = [];
                    public function getLocale() { return $GLOBALS['locale']; }
                    public function getPost($name = null) { return $name === null ? $this->post : ($this->post[$name] ?? null); }
                    public function getGet($name) { return $this->query[$name] ?? null; }
                };
            }
        };
        $read = static function ($url = '') use ($controller) {
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $controller->request->query);
            return $controller->edit(15);
        };
        $post = static function ($fields) use ($controller) {
            session()->set('error', null);
            $controller->request->post = $fields;
            return $controller->update(15)->path;
        };
        $html = $read();
        checkProfile(hiddenReview($html, 'record_revision') === $revision, 'Editor and drawer disagree');
        $drawer = ['record_revision'=>$revision, 'phone'=>'0591111111', 'return_to'=>'patient/15'] +
            array_intersect_key($original, array_flip(['first_name','last_name','date_of_birth','gender']));
        $full = ['edit_alerts'=>'1', 'alert_revision'=>hiddenReview($html, 'alert_revision'),
            'alert_diabetes'=>'1', 'alert_diabetes_details'=>'draft alert'] + $drawer;

        foreach ([null, [], 'bad', str_repeat('0', 64)] as $bad) {
            $fields = ['record_revision'=>$bad] + $drawer;
            if ($bad === null) unset($fields['record_revision']);
            $review = $read($post($fields));
            checkProfile(str_contains($review, $labels['PatientProfile']['changed']) && !str_contains($review, $drawer['phone']), 'Invalid review restored');
        }
        $store->winner = ['date_of_birth'=>'1991-02-03'];
        $review = $read($post($full));
        checkProfile(str_contains($review, '1991-02-03') && !str_contains($review, 'draft alert'), 'Stale full editor');
        checkProfile(!$store->writes && !$store->logs, 'Stale write audited or persisted');

        $store->row = $original;
        $url = $post(['phone'=>'bad'] + $full);
        // The random hexadecimal retry value can itself contain the sequence "bad".
        checkProfile(preg_match('/^return_to=patient%2F15&retry=[a-f0-9]{32}$/D', parse_url($url, PHP_URL_QUERY)) === 1,
            'Invalid return context');
        $review = $read($url);
        checkProfile(str_contains($review, 'value="bad"') && str_contains($review, 'draft alert')
            && str_contains($review, $labels['UI']['patientValidationPhoneFormat']), 'Matching validation draft lost');
        switchLanguage($initialLocale === 'en' ? 'ar' : 'en');
        $review = $read('?retry='.$controller->languageRetry);
        checkProfile(str_contains($review, $labels['UI']['patientValidationPhoneFormat'])
            && str_contains($review, 'draft alert'), 'Language switch lost or mistranslated fields');
        switchLanguage($initialLocale);
        $store->row['phone'] = '0593333333';
        $review = $read('?retry='.$controller->languageRetry);
        checkProfile(str_contains($review, '0593333333') && !str_contains($review, 'value="bad"')
            && !str_contains($review, 'draft alert') && !str_contains($review, 'id="phone-error"'), 'Stale language retry');

        $store->row = $original;
        $url = $post(['email'=>'taken@example.test', 'phone'=>'٠٥٩۱۲۳٤٥۶۸', 'notes'=>"\r\nDraft نص"] + $full);
        switchLanguage($initialLocale === 'en' ? 'ar' : 'en');
        $store->row['alert_diabetes_details'] = 'later alert';
        $review = $read($url);
        checkProfile(str_contains($review, 'value="0591234568"') && str_contains($review, ">\n\r\nDraft نص</textarea>"),
            'Language retry lost normalized phone or leading blank line');
        checkProfile(str_contains($review, 'later alert') && !str_contains($review, 'draft alert')
            && str_contains($review, 'taken@example.test') && str_contains($review, $labels['UI']['patientEmailInClinic']), 'Alert changed during duplicate email recovery');
        switchLanguage($initialLocale);
        $review = $read($post($full));
        checkProfile(str_contains($review, $labels['UI']['patientAlertsChanged']) && str_contains($review, $drawer['phone'])
            && !str_contains($review, 'draft alert'), 'Alert conflict lost demographics or restored obsolete evidence');
        $url = $post($full);
        $store->row['city'] = 'New city';
        $review = $read($url);
        checkProfile(str_contains($review, 'New city') && !str_contains($review, $drawer['phone']), 'Alert conflict rebased stale profile');
        checkProfile(!$store->writes && !$store->logs, 'Conflict or validation mutated patient');

        $store->row = $original;
        $store->winner = ['alert_diabetes_details'=>'later alert'];
        checkProfile($post($drawer + ['alert_diabetes'=>'0', 'medical_history'=>'', 'insurance_number'=>'']) === 'patient/15', 'Drawer save failed');
        $expected = ['phone'=>$drawer['phone'], 'alert_diabetes_details'=>'later alert'] + $original;
        ksort($expected);
        ksort($store->row);
        checkProfile($store->row === $expected, 'Drawer overwrote unrelated fields');
        $post(['phone'=>'0592222222'] + $drawer);
        checkProfile($store->logs === 1 && count($store->writes) === 1, 'Stale drawer wrote again');
        $html = $read();
        $post(['record_revision'=>hiddenReview($html, 'record_revision'), 'alert_revision'=>hiddenReview($html, 'alert_revision'),
            'alert_diabetes'=>'0', 'email'=>''] + $full);
        checkProfile($store->logs === 2 && $store->row['alert_diabetes'] === 0 && $store->row['alert_diabetes_details'] === null
            && $store->row['email'] === null && $store->row['medical_history'] === $original['medical_history'], 'Reviewed change failed');

        foreach (['drawer', 'full'] as $editor) {
            $store->row = $original;
            $store->winner = ['notes'=>"original\r\nnotes"];
            $writes = count($store->writes);
            $post(['notes'=>"original\r\nnotes"] + ($editor === 'full' ? $full : $drawer));
            checkProfile(count($store->writes) === $writes && $store->row['phone'] === $original['phone'],
                "$editor bypassed the review when another operator changed only line endings");
            foreach ([null, '', "\n<سجل> & 0\r\nsecond\rthird  \n", "\r\n\r\n0", " 0 "] as $stored) {
                $store->row = ['notes'=>$stored] + $original;
                $html = $read();
                $fields = ['record_revision'=>hiddenReview($html, 'record_revision')] + $drawer;
                if ($editor === 'full') {
                    $fields += ['edit_alerts'=>'1', 'alert_revision'=>hiddenReview($html, 'alert_revision')];
                }
                // HTML normalizes newlines and consumes the first LF. Form submission sends CRLF.
                checkProfile(preg_match('/<textarea id="notes"[^>]*>(.*?)<\/textarea>/s', $html, $match) === 1, 'Missing patient notes');
                $text = html_entity_decode(str_replace(["\r\n", "\r"], "\n", $match[1]), ENT_QUOTES, 'UTF-8');
                $posted = str_replace("\n", "\r\n", preg_replace('/^\n/', '', $text));
                $writes = count($store->writes);
                $post(['notes'=>$posted, 'phone'=>'٠٥٩۱۲۳٤٥۶۸'] + $fields);
                checkProfile(count($store->writes) === $writes + 1 && $store->row['phone'] === '0591234568', "$editor mixed digits rejected");
                checkProfile(!array_key_exists('notes', $store->writes[$writes]) && $store->row['notes'] === $stored, "$editor rewrote unchanged notes");
            }
            foreach ([" 0", "\r\nEdited نص\r\n", ''] as $edit) {
                $fields['record_revision'] = hiddenReview($read(), 'record_revision');
                $post(['notes'=>$edit] + $fields);
                checkProfile($store->row['notes'] === $edit, "$editor discarded intentional notes edit");
            }
        }
    }
    echo "Patient profile review checks passed\n";
}
