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
    foreach (['Libraries/StudioContext', 'Libraries/FormRetry', 'Libraries/PatientProfileReview', 'Controllers/Patient'] as $file) {
        require APPPATH . $file . '.php';
    }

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
        public function __construct() {
            $this->patientModel = new class {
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
                public ?string $retry = null;
                public function getGet($key) { return $key === 'retry' ? $this->retry : 'appointment/create'; }
                public function getLocale() { return $GLOBALS['locale']; }
                public function getPost($key = null) { return $key === null ? $this->post : ($this->post[$key] ?? null); }
            };
            $this->response = new class {
                public int $status = 200;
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
        verify(!str_contains($html, 'data-recovered'), 'New registration marked as recovered');
        checkActions($html, ['save_and_book', 'save_only']);
        checkForm(view('patient/partials/quick_create_modal'));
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
            foreach ([$patient->create(), view('patient/partials/quick_create_modal')] as $html) {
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
    }
    echo "Patient registration context checks passed (EN/AR).\n";
}
