<?php
// No CI bootstrap, storage, signature renderer or database connection.
namespace App\Controllers { class BaseController { public $localeResolver, $request, $response; } }
namespace App\Libraries { class ApiRuntimeContext { static function setClinicId($id) { \check($id === 3); } } }
namespace App\Models {
    class ClinicModel {
        function where() { return $this; }
        function first() { return ['id'=>3, 'uuid'=>'test']; }
    }
    class SettingsModel {
        function withoutTenantScope() { return $this; }
        function where() { return $this; }
        function findAll() {
            return [['setting_key'=>'kiosk_enabled','setting_value'=>'1','setting_type'=>'boolean'],
                ['setting_key'=>'kiosk_pin_hash','setting_value'=>'synthetic','setting_type'=>'string']];
        }
    }
    class PatientModel {
        public array $filters = [], $writes = [];
        public string $phone = '0591234567';
        function select() { return $this; }
        function where($name, $value) { $this->filters[$name] = $value; return $this; }
        function first() {
            \check($this->filters === ['clinic_id'=>3,'id'=>7,'status'=>'active','deleted_at'=>null]);
            $this->filters = [];
            return ['id'=>7,'phone'=>$this->phone];
        }
        function update($id, $changes) {
            \check($id === 7 && $this->filters === ['clinic_id'=>3,'status'=>'active','deleted_at'=>null,'phone'=>$this->phone]);
            $this->filters = [];
            $this->writes[] = $changes;
            $this->phone = $changes['phone'] ?? $this->phone;
            return true;
        }
    }
    class AppointmentModel {
        public string $status = 'scheduled';
        public string $patientStatus = 'active';
        public ?string $deletedAt = null;
        public string $date = '';
        public int $updates = 0;
        public array $wheres = [];
        public $onUpdate = null;
        function scheduleBuilder() { $this->wheres = []; return $this; }
        function select() { return $this; }
        function join() { return $this; }
        function where($name, $value = null) { $this->wheres[$name] = $value; return $this; }
        function get() { return $this; }
        function getRowArray() {
            $wantStatus = $this->wheres['appointments.status'] ?? null;
            $wantClinic = $this->wheres['appointments.clinic_id'] ?? null;
            $wantPatient = $this->wheres['appointments.patient_id'] ?? null;
            $wantId = $this->wheres['appointments.id'] ?? null;
            $wantDate = $this->wheres['appointments.appointment_date'] ?? null;
            $wantPatientStatus = $this->wheres['patients.status'] ?? null;
            $ok = $wantClinic === 3
                && $wantPatient === 7
                && $wantId === 55
                && $wantDate === $this->date
                && $wantStatus === $this->status
                && $wantPatientStatus === $this->patientStatus
                && $this->deletedAt === null;
            $this->wheres = [];
            return $ok ? [
                'id' => 55, 'status' => $this->status, 'appointment_date' => $this->date,
                'appointment_time' => '10:00:00', 'appointment_type' => 'checkup',
                'patient_id' => 7, 'phone' => '0591234567', 'first_name' => 'A', 'last_name' => 'B',
            ] : null;
        }
        function update($id, $changes) {
            \check($id === 55 && ($this->wheres['status'] ?? null) === 'scheduled' && ($changes['status'] ?? null) === 'confirmed');
            $this->wheres = [];
            if ($this->status !== 'scheduled') return false;
            $this->status = 'confirmed';
            ++$this->updates;
            if ($this->onUpdate) ($this->onUpdate)();
            return true;
        }
    }
}
namespace App\Services {
    class PlanGuard {
        function isFeatureEnabled() { return true; }
        function assertFeature() {}
    }
    class ContractSigningService {
        const ACTOR_KIOSK = 'kiosk';
        public int $calls = 0;
        function sign(...$args) {
            \check(array_slice($args,0,3) === [3,8,7] && end($args) === 'current');
            ++$this->calls;
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    require __DIR__.'/../../app/Services/SettingsService.php';
    require __DIR__.'/../../app/Controllers/Kiosk.php';
    function check(bool $ok) { if (!$ok) throw new RuntimeException('Failed at '.debug_backtrace()[0]['line']); }
    function session() { return $GLOBALS['kiosk']; }
    function db_connect() { return $GLOBALS['kiosk']; }
    function csrf_token() { return 'synthetic'; }
    function csrf_hash() { return 'fixture'; }
    function lang($key) { return $key; }
    function base_url($path) { return 'https://fixture.invalid/' . $path; }
    function redirect() {
        return new class {
            public string $to = '';
            public array $flash = [];
            function to($url) { $this->to = $url; return $this; }
            function back() { $this->to = 'BACK'; return $this; }
            function with($key, $val) { $this->flash[$key] = $val; return $this; }
        };
    }
    $kiosk = new class extends App\Controllers\Kiosk {
        public array $state = [], $post = [];
        public bool $ajax = true;
        function __construct() {
            $this->localeResolver = $this->request = $this->response = $this;
            $this->clinicModel = new App\Models\ClinicModel();
            $this->patientModel = new App\Models\PatientModel();
            $this->appointmentModel = new App\Models\AppointmentModel();
            $this->appointmentModel->date = date('Y-m-d');
            $this->settingsModel = new App\Models\SettingsModel();
            $this->planGuard = new App\Services\PlanGuard();
            $this->contractSigningService = new App\Services\ContractSigningService();
        }
        function resolve() { return 'en'; }
        function apply() {}
        function get($key) { return $this->state[$key] ?? null; }
        function set($key, $value = null) {
            if (is_array($key)) { foreach ($key as $k => $v) $this->state[$k] = $v; }
            else { $this->state[$key] = $value; }
        }
        function remove($keys) { foreach ((array) $keys as $key) unset($this->state[$key]); }
        function isAJAX() { return $this->ajax; }
        function getPost($key) { return $this->post[$key] ?? null; }
        function getIPAddress() { return '192.0.2.1'; }
        function getUserAgent() { return 'offline'; }
        function setJSON($result) { return $result; }
        function affectedRows() { return 1; }
        function writes() { return $this->patientModel->writes; }
        function signatures() { return $this->contractSigningService->calls; }
        function patient() { return $this->patientModel; }
        function appointment() { return $this->appointmentModel; }
    };
    $kiosk->state = ['kiosk_pin_clinic_id'=>3,'kiosk_pin_ok_until'=>time()+60,
        'kiosk_last_clinic'=>3,'kiosk_patient_until'=>time()+60,'kiosk_activity_key'=>'test',
        'kiosk_selected'=>7,'kiosk_last_phone'=>'0591234567','kiosk_revision'=>'current',
        'kiosk_allowed_contracts'=>[8],'kiosk_draft'=>8];
    $kiosk->post = ['patient_id'=>9,'activity_key'=>'test','phone'=>'٠٥٩ ٥٥٥-١٢٣٤'];
    check($kiosk->updateDetails('test')['recovery'] === 'reset' && !$kiosk->writes());
    $kiosk->post['patient_id'] = 7;
    $kiosk->post['phone'] = '(1234)';
    check($kiosk->updateDetails('test')['recovery'] === 'correct' && !$kiosk->writes());
    $kiosk->post['phone'] = '٠٥٩ ٥٥٥-١٢٣٤';
    check($kiosk->updateDetails('test')['success'] && $kiosk->writes() === [['phone'=>'0595551234']]);
    $kiosk->post += ['contract_id'=>8,'revision'=>'outdated','signer_name'=>'Example','signature_data'=>'fixture'];
    check($kiosk->signContract('test')['recovery'] === 'review' && !$kiosk->signatures());
    $kiosk->post['revision'] = 'current';
    check($kiosk->signContract('test')['success']);
    check(!$kiosk->signContract('test')['success'] && $kiosk->signatures() === 1);
    $kiosk->state['kiosk_patient_until'] = time()-1;
    check($kiosk->updateDetails('test')['recovery'] === 'reset' && !isset($kiosk->state['kiosk_last_phone']));

    // Kiosk::confirm dropped-connection retry and privacy boundaries.
    $kiosk->ajax = false;
    $kiosk->patient()->phone = '0591234567';
    $patientUntil = time() + 45;
    $kiosk->state = [
        'kiosk_pin_clinic_id'=>3,'kiosk_pin_ok_until'=>time()+300,
        'kiosk_last_clinic'=>3,'kiosk_patient_until'=>$patientUntil,
        'kiosk_activity_key'=>'confirm-key-1234','kiosk_selected'=>7,
        'kiosk_last_phone'=>'0591234567','kiosk_allowed_appointments'=>[55],
    ];
    $kiosk->post = ['patient_id'=>'7abc','appointment_id'=>'55','activity_key'=>'confirm-key-1234'];
    check(($kiosk->confirm('test')->flash['error'] ?? null) === 'Kiosk.msgReenterMobile' && $kiosk->appointment()->updates === 0);
    $kiosk->post = ['patient_id'=>'7','appointment_id'=>'55abc','activity_key'=>'confirm-key-1234'];
    check(($kiosk->confirm('test')->flash['error'] ?? null) === 'Kiosk.msgInvalidAppointment' && $kiosk->appointment()->updates === 0);

    // First confirmation succeeds once, clears all patient identity/grants, and stores only an opaque digest.
    $kiosk->post = ['patient_id'=>'7','appointment_id'=>'55','activity_key'=>'confirm-key-1234'];
    $first = $kiosk->confirm('test');
    $completion1 = $first->flash['kiosk_completion'] ?? null;
    check($completion1 !== null && $completion1['message'] === 'Kiosk.msgAppointmentConfirmed');
    check($completion1['expires'] <= $patientUntil && $kiosk->appointment()->updates === 1);
    check(!isset($kiosk->state['kiosk_last_phone'], $kiosk->state['kiosk_selected'], $kiosk->state['kiosk_activity_key'], $kiosk->state['kiosk_allowed_appointments']));
    $encodedReplay = json_encode($kiosk->state['kiosk_confirm_replay'] ?? []);
    check(isset($kiosk->state['kiosk_confirm_replay']['digest']) && !str_contains($encodedReplay, '0591234567') && !str_contains($encodedReplay, 'confirm-key-1234'));

    // Exact retry reconciles completion with original expiry and zero extra writes.
    $retry = $kiosk->confirm('test');
    check(($retry->flash['kiosk_completion']['message'] ?? null) === 'Kiosk.msgAppointmentConfirmed');
    check(($retry->flash['kiosk_completion']['expires'] ?? null) === $completion1['expires']);
    check($kiosk->appointment()->updates === 1 && !isset($kiosk->state['kiosk_last_phone'], $kiosk->state['kiosk_activity_key']));

    // Different appointment / patient / activity key fail closed without stale success or new confirmation.
    foreach ([
        ['patient_id'=>'7','appointment_id'=>'56','activity_key'=>'confirm-key-1234'],
        ['patient_id'=>'8','appointment_id'=>'55','activity_key'=>'confirm-key-1234'],
        ['patient_id'=>'7','appointment_id'=>'55','activity_key'=>'other-key-5678'],
    ] as $badPost) {
        $kiosk->post = $badPost;
        check(($kiosk->confirm('test')->flash['error'] ?? null) === 'Kiosk.msgReenterMobile');
    }

    // Reception changing status invalidates replay and removes receipt.
    $kiosk->post = ['patient_id'=>'7','appointment_id'=>'55','activity_key'=>'confirm-key-1234'];
    $kiosk->appointment()->status = 'cancelled';
    check(($kiosk->confirm('test')->flash['error'] ?? null) === 'Kiosk.msgReenterMobile');
    check(!isset($kiosk->state['kiosk_confirm_replay']));

    // Expired receipt fails closed and clears itself.
    $kiosk->appointment()->status = 'confirmed';
    $kiosk->state['kiosk_confirm_replay'] = ['clinic_id'=>3,'digest'=>hash('sha256', "kiosk-confirm\0"."3\0confirm-key-1234\0"."7\0"."55"),'expires'=>time()-1];
    check(($kiosk->confirm('test')->flash['error'] ?? null) === 'Kiosk.msgReenterMobile');
    check(!isset($kiosk->state['kiosk_confirm_replay']));

    // Clearing kiosk session removes replay receipt while preserving device unlock.
    $kiosk->state['kiosk_confirm_replay'] = ['clinic_id'=>3,'digest'=>str_repeat('a', 64),'expires'=>time()+60];
    (new ReflectionMethod(App\Controllers\Kiosk::class, 'clearKioskSession'))->invoke($kiosk);
    check(!isset($kiosk->state['kiosk_confirm_replay']) && isset($kiosk->state['kiosk_pin_clinic_id']));

    // Clock boundary crossing patient expiry during update must not extend completion or store replay receipt.
    $past = time() - 2;
    $kiosk->appointment()->status = 'scheduled';
    $kiosk->appointment()->updates = 0;
    $kiosk->appointment()->onUpdate = static function () use ($kiosk, $past): void {
        $kiosk->state['kiosk_patient_until'] = $past;
    };
    $kiosk->state = [
        'kiosk_pin_clinic_id'=>3,'kiosk_pin_ok_until'=>time()+300,
        'kiosk_last_clinic'=>3,'kiosk_patient_until'=>time()+10,
        'kiosk_activity_key'=>'confirm-key-edge','kiosk_selected'=>7,
        'kiosk_last_phone'=>'0591234567','kiosk_allowed_appointments'=>[55],
    ];
    $kiosk->post = ['patient_id'=>'7','appointment_id'=>'55','activity_key'=>'confirm-key-edge'];
    $edge = $kiosk->confirm('test');
    $kiosk->appointment()->onUpdate = null;
    check($kiosk->appointment()->updates === 1);
    check(($edge->flash['kiosk_completion']['expires'] ?? PHP_INT_MAX) <= $past);
    check(!isset($kiosk->state['kiosk_confirm_replay']));
    check(($kiosk->confirm('test')->flash['error'] ?? null) === 'Kiosk.msgReenterMobile');

    echo "Kiosk contact, stale review, signature replay, confirm retry and expiry passed.\n";
}
