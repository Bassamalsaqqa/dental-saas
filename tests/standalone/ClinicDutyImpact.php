<?php
declare(strict_types=1);

// Pure in-memory fixtures. No framework boot, database access, session or HTTP.
namespace CodeIgniter\I18n {
    final class Time {
        public static function now($zone) { return new \DateTimeImmutable('2026-12-28 10:00:00', $zone); }
    }
}
namespace CodeIgniter\Database {
    class BaseConnection {
        public int $transDepth = 1;
        public bool $profile = false;
        public bool $assigned = true;
        public function query($sql) {
            check($sql === 'scoped memberships LOCK IN SHARE MODE', 'current assignment read');
            return new class($this->assigned) {
                public function __construct(private bool $assigned) {}
                public function getRowArray() { return $this->assigned ? ['id'=>5] : null; }
            };
        }
        public array $rows = [];
        public function tableExists($table) { return $table === 'clinic_provider_profiles'; }
        public function fieldExists($field, $table) { return $field === 'provider_user_id' && $table === 'appointments'; }
        public function table($name) { return new Query($this, $name); }
    }
    final class Query {
        private array $scope = [];
        private array $closed = [];
        private array $open = [];
        private string $today = '';
        private string $key = '';
        public function distinct() { return $this; }
        public function whereIn($key,$ids) { return $this; }
        public function __construct(private BaseConnection $db, private string $name) {}
        public function select($fields) {
            if (in_array($fields,['appointment_id','source_appointment_id'],true)) { $this->key=$fields; return $this; }
            if ($this->name === 'clinic_users m' && $fields === 'm.id') return $this;
            check($fields === 'id, appointment_date, appointment_time, duration, status', 'no patient details');
            return $this;
        }
        public function where($key, $value = null) {
            if ($this->key && $key === 'clinic_id' && $value === 7) return $this;
            if ($this->name === 'clinic_users m') $this->scope[$key] = $value;
            elseif (is_array($key)) $this->scope = $key;
            elseif ($key === 'appointment_date >=') $this->today = $value;
            else throw new \RuntimeException('Unexpected condition');
            return $this;
        }
        public function join($table, $condition, $kind) {
            check($table === 'clinic_provider_profiles p' && str_contains($condition, 'p.clinic_id=m.clinic_id')
                && str_contains($condition, 'p.user_id=m.user_id') && $kind === 'left', 'clinic profile match');
            return $this;
        }
        public function limit($value) { check($value === 1, 'bounded affected membership'); return $this; }
        public function getCompiledSelect() {
            check($this->scope['m.role_id'] === 9 && $this->scope['m.status'] === 'active'
                && $this->scope['m.clinic_id'] === 7, 'shared role guard scope');
            return 'scoped memberships';
        }
        public function groupStart() { return $this; }
        public function groupEnd() { return $this; }
        public function orderBy($key) { return $this; }
        public function whereNotIn($key, $items) { $this->closed = $items; return $this; }
        public function orWhereIn($key, $items) { $this->open = $items; return $this; }
        public function get($limit = null, $offset = null) {
            if ($this->key) return new class {public function getResultArray(){return [];}};
            if ($this->name === 'settings') return $this;
            check($this->name === 'appointments' && $limit === 100 && $this->scope === [
                'clinic_id'=>7, 'provider_user_id'=>8, 'deleted_at'=>null,
            ], 'clinic, doctor, deleted and bounded read');
            $rows = array_filter($this->db->rows, fn($row) =>
                !in_array($row['status'], $this->closed, true)
                && ($row['appointment_date'] >= $this->today || in_array($row['status'], $this->open, true)));
            return new class(array_slice($rows, $offset, $limit)) {
                public function __construct(private array $rows) {}
                public function getResultArray() { return $this->rows; }
            };
        }
        public function getRowArray() {
            check($this->scope === ['clinic_id'=>7, 'setting_key'=>'timezone'], 'clinic-local time');
            return ['setting_value'=>'Asia/Amman', 'setting_type'=>'string'];
        }
        public function countAllResults() {
            check($this->name === 'clinic_provider_profiles' && $this->scope === [
                'clinic_id'=>7, 'user_id'=>8, 'is_clinician'=>1,
            ], 'explicit local clinician');
            return (int)$this->db->profile;
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2).'/app/');
    require APPPATH.'Libraries/AppointmentLabels.php';
    foreach (['ClinicDutyImpact', 'ClinicMembershipService', 'ClinicTemporalPolicyService','ClinicSchedulingSettings',
        'ClinicScheduleAvailabilityService','AppointmentEffectiveSchedule','StagedEvidenceSchema','ProviderDirectoryService'] as $file) {
        require APPPATH.'Services/'.$file.'.php';
    }
    function check(bool $condition, string $message): void {
        if (!$condition) throw new RuntimeException($message);
    }
    function lang($key) { [$group,$label] = explode('.', $key, 2); return $GLOBALS['messages'][$group][$label] ?? throw new RuntimeException($key); }
    function esc($text, $context = '') { return htmlspecialchars((string)$text, ENT_QUOTES); }
    function workflow_context_url($path) { return '/'.$path; }
    $db = new CodeIgniter\Database\BaseConnection();
    $impact = new App\Services\ClinicDutyImpact($db);
    $role = ['slug'=>'receptionist'];
    $booking = ['id'=>42, 'appointment_date'=>'2026-12-28', 'appointment_time'=>'11:00:00', 'duration'=>30, 'status'=>'confirmed'];
    check(!$impact->blocks(7, 8), 'clear preview');
    $db->rows = [$booking];
    check($impact->blocks(7, 8) && $impact->blocks(7, 8, $role), 'fresh booking blocks departure and demotion');
    check(!$impact->blocks(7, 8, ['slug'=>'senior_doctor']), 'doctor remains eligible');
    $db->profile = true;
    check(!$impact->blocks(7, 8, $role) && $impact->blocks(7, 8), 'profile survives duty change only');
    $db->profile = false;
    $db->rows = [];
    check(!$impact->blocks(7, 8), 'after reassignment the former doctor can leave');
    foreach (['completed','no_show','cancelled'] as $status) {
        $db->rows[] = ['status'=>$status] + $booking;
    }
    $db->rows[] = ['appointment_time'=>'09:30:00'] + $booking;
    check(!$impact->blocks(7, 8), 'closed or elapsed bookings preserve history');
    foreach (['arrived','ready','in_chair','checkout'] as $status) {
        $db->rows = [['appointment_date'=>'2026-12-27','status'=>$status] + $booking];
        check($impact->blocks(7, 8), 'unresolved '.$status);
    }
    $db->rows = array_fill(0, 100, ['appointment_time'=>'09:00:00'] + $booking);
    $db->rows[] = ['appointment_time'=>'09:45:00'] + $booking;
    check($impact->blocks(7, 8), 'ongoing booking beyond first batch');
    $doctor = ['id'=>9, 'slug'=>'doctor', 'clinic_id'=>7, 'is_active'=>1];
    check(!$impact->removesRoster($doctor, $doctor), 'ordinary edit is unaffected');
    check($impact->removesRoster($doctor, ['is_active'=>0] + $doctor), 'shared role disable requires review');
    check($impact->removesRoster($doctor, ['slug'=>'reception'] + $doctor), 'doctor slug loss requires review');
    $db->assigned = false;
    check(!$impact->removesRoster($doctor, ['is_active'=>0] + $doctor), 'role may be retired after moves');
    $db->transDepth = 0;
    try { $impact->blocks(7, 8); throw new RuntimeException('missing transaction accepted'); }
    catch (LogicException $e) {}
    foreach (['en','ar'] as $locale) {
        foreach (['UserRole','UI'] as $group) $messages[$group] = require APPPATH."Language/$locale/$group.php";
        $refreshVisits = '/users/8?tab=profile#assigned-visits';
        $assignedVisits = $impact->visits(7, 8);
        ob_start();
        require APPPATH.'Views/users/partials/assigned_visits.php';
        $html = ob_get_clean();
        check(str_contains($html, 'href="/appointment/42"') && str_contains($html, $refreshVisits)
            && str_contains($html, lang(App\Services\ClinicMembershipService::resultLabel(['code'=>'assigned_visits'])))
            && lang('UI.clinicAdminCode_assigned_visits') !== '', 'localized reassignment and retry');
        $assignedVisits = [];
        ob_start();
        require APPPATH.'Views/users/partials/assigned_visits.php';
        check(str_contains(ob_get_clean(), lang('UserRole.noAssignedVisits')), 'successful empty review');
        unset($assignedVisits);
        $visitCheckFailed = true;
        ob_start();
        require APPPATH.'Views/users/partials/assigned_visits.php';
        $error = ob_get_clean();
        check(str_contains($error, lang('UserRole.visitCheckFailed')) && !str_contains($error, '/appointment/'), 'failed review stays unknown');
        $visitCheckFailed = false;
    }
    echo "Clinic duty and visit recovery EN/AR passed\n";
}
