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
    $kiosk = new class extends App\Controllers\Kiosk {
        public array $state = [], $post = [];
        function __construct() {
            $this->localeResolver = $this->request = $this->response = $this;
            $this->clinicModel = new App\Models\ClinicModel();
            $this->patientModel = new App\Models\PatientModel();
            $this->settingsModel = new App\Models\SettingsModel();
            $this->planGuard = new App\Services\PlanGuard();
            $this->contractSigningService = new App\Services\ContractSigningService();
        }
        function resolve() { return 'en'; }
        function apply() {}
        function get($key) { return $this->state[$key] ?? null; }
        function set($key, $value) { $this->state[$key] = $value; }
        function remove($keys) { foreach ($keys as $key) unset($this->state[$key]); }
        function isAJAX() { return true; }
        function getPost($key) { return $this->post[$key] ?? null; }
        function getIPAddress() { return '192.0.2.1'; }
        function getUserAgent() { return 'offline'; }
        function setJSON($result) { return $result; }
        function affectedRows() { return 1; }
        function writes() { return $this->patientModel->writes; }
        function signatures() { return $this->contractSigningService->calls; }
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
    echo "Kiosk contact, stale review, signature replay and expiry passed.\n";
}
