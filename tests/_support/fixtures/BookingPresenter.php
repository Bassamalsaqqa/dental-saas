<?php
// CLI-only real booking presenter; explicit synthetic context, no framework/DB.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3) . '/app/');
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$scenario = $argv[2] ?? 'legacy';
$translations = [];
foreach (['ClinicRooms','UI','Studio','DoctorScheduling','DoctorSchedulingOutcome','DoctorScheduleSettings','Finance','UserRole'] as $group) {
    if (file_exists(APPPATH.'Language/'.$locale.'/'.$group.'.php')) {
        $translations[$group] = require APPPATH.'Language/'.$locale.'/'.$group.'.php';
    }
}
function lang($key, $args = []) { [$group,$name] = explode('.', $key, 2); $value = $GLOBALS['translations'][$group][$name] ?? $key; foreach($args as $k=>$v) $value=str_replace('{'.$k.'}',(string)$v,$value); return $value; }
function esc($value, $context = null) { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function old($key, $default = null) {
    // Conflicting flash from another tab must never override the scoped draft.
    if ($GLOBALS['scenario'] === 'reentry' && $key === 'room_id') return '31';
    if ($GLOBALS['scenario'] === 'create-errors') {
        $old = ['patient_id'=>'6', 'provider_user_id'=>'12', 'duration'=>'90', 'notes'=>'Other booking'];
        return $old[$key] ?? $default;
    }
    return $default;
}
function getAppointmentDuration() { return 30; }
function has_permission($module, $action) {
    if ($module === 'patients' && $GLOBALS['scenario'] === 'create-dynamic') return $action === 'view';
    if ($module === 'patients' && $GLOBALS['scenario'] === 'clinic-registration') return true;
    if ($module === 'appointments' && $GLOBALS['scenario'] === 'create-only') return $action === 'create';
    if ($module === 'appointments' && $action === 'view' && $GLOBALS['scenario'] !== 'setup-reader') return true;
    return in_array($GLOBALS['scenario'],['setup-both','setup-room','setup-doctor','settings','user-show','user-paused','user-staff'],true); }
require_once APPPATH.'Libraries/ApiRuntimeContext.php';
require APPPATH.'Libraries/BookingDraft.php';
require APPPATH.'Libraries/StudioContext.php';
function session($key = null) {
    if ($key !== null) return ['user_id' => 5, 'active_clinic_id' => 8][$key] ?? null;
    return new class {
        public function getTempKeys() { return []; }
        public function setTempdata($key, $value, $ttl) {}
    };
}
function site_url($path) { return base_url($path); }
function base_url($path) { return 'http://synthetic.invalid/'.$path; }
function csrf_field() { return '<input type="hidden" name="csrf_test" value="synthetic">'; }
function view($name, $data = []) {
    if (!in_array($name, ['settings/partials/rooms'], true)) return '';
    extract($data); ob_start(); require APPPATH.'Views/'.$name.'.php'; return ob_get_clean();
}
function helper($name) {}
function asset_version($file) { return 'synthetic'; }
function workflow_back($path, $return = null) { return base_url($path); }
function workflow_context_url($path, $return = null) { return base_url($path); }
function formatTime($time) { return (string)$time; }
function formatDate($date) { return (string)$date; }
function formatDateTime($date) { return (string)$date; }
function settings() { return new class { public function get($k, $d = null) { return $k === 'timezone' ? 'Asia/Jerusalem' : ($k === 'currency' ? 'ILS' : ($d ?? 'ILS')); } public function getCurrencySymbol() { return '₪'; } }; }
require_once APPPATH.'Services/ProviderCurrencySummary.php';

if (in_array($scenario, ['user-show', 'user-paused', 'user-staff'], true)) {
    $renderer = function() use ($locale, $scenario) {
        $schedule_provider = $scenario === 'user-staff' ? null : ['user_id' => 15, 'is_bookable' => $scenario === 'user-show'];
        $viewed_user = (object)['id' => 15, 'first_name' => 'Ahmad', 'last_name' => 'Doctor', 'email' => 'ahmad@denta.local', 'phone' => '0599112233', 'active' => 1, 'membership_status' => 'active'];
        $viewed_user_roles = [['id' => 2, 'name' => 'Doctor']];
        $current_user = (object)['id' => 1];
        $membership_status = 'active';
        $is_self = false;
        $teamFinance = true;
        $canEditTeamFinance = true;
        $effectiveAccess = [];
        $canEditUsers = true;
        $canDeleteUsers = false;
        $provider_finance_summary = ['provider_share_total' => 1000, 'provider_paid_total' => 600, 'provider_balance_total' => 400, 'payout_count' => 3];
        $provider_payout_rows = [];
        $provider_payment_rows = [];
        $departments = [];
        $return_to = 'users';
        $workflow_back = static fn($r) => base_url('users');
        $workflow_context_url = static fn($u) => base_url($u);
        $formatDate = static fn($d) => (string)$d;
        $formatDateTime = static fn($d) => (string)$d;
        $studioInitials = static fn($n) => 'AD';
        echo '<!doctype html><html lang="' . $locale . '" dir="' . ($locale === 'ar' ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"></head><body class="studio"><main>';
        require APPPATH . 'Views/users/show.php';
        echo '</main></body></html>';
    };
    $mockThis = new class {
        public function extend($l) { return ''; }
        public function section($s) { return ''; }
        public function endSection() { return ''; }
    };
    $bound = \Closure::bind($renderer, $mockThis);
    $bound();
    exit(0);
}

if (in_array($scenario, ['hours', 'hours-clinic', 'hours-advanced'], true)) {
    $settings = [
        'working_hours_start' => '09:00',
        'working_hours_end' => '17:00',
        'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
        'booking_chair_count' => 2,
        'booking_chair_names' => ['Doctor 1', 'Doctor 2'],
        'dynamic_doctor_scheduling_enabled' => '0',
        'appointment_duration' => 30
    ];
    $settings['scheduling_mode'] = $scenario === 'hours-clinic' ? 'clinic_only' : ($scenario === 'hours-advanced' ? 'advanced' : 'legacy');
    $settings['dynamic_doctor_scheduling_enabled'] = $settings['scheduling_mode'] === 'legacy' ? '0' : '1';
    $settingsEdit = true;
    $max_booking_chair_count = 3;
    $provider_settings = ['schema_ready' => false, 'members' => []];
    $is_rtl = $locale === 'ar';
    echo '<!doctype html><html lang="' . $locale . '" dir="' . ($locale === 'ar' ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"></head><body class="studio"><main>';
    require APPPATH.'Views/settings/partials/hours.php';
    echo '</main></body></html>';
    exit(0);
}
require APPPATH.'Libraries/ProviderDisplayLabel.php';
require_once APPPATH.'Libraries/AppointmentLabels.php';
require APPPATH.'Libraries/AppointmentRoomLabel.php';
if ($scenario === 'room-record') {
    $visit = ['id'=>9, 'first_name'=>'Synthetic', 'last_name'=>'Patient', 'appointment_time'=>'09:00', 'duration'=>30, 'appointment_type'=>'consultation', 'status'=>'scheduled', 'provider_user_id'=>11, 'chair_name'=>'Doctor snapshot', 'room_id'=>4, 'room_name_snapshot'=>'Recorded <room>'];
    $stageLabels=['scheduled'=>'Scheduled']; $returnContext='appointments';
    require APPPATH.'Views/components/workflows/appointment_record.php'; exit(0);
}
require_once APPPATH.'Services/ProviderCurrencySummary.php';
$editing = in_array($scenario, ['edit', 'edit-dynamic', 'edit-unassigned', 'edit-unavailable', 'edit-locked', 'edit-locked-legacy-empty', 'edit-legacy'], true);
$appointment = [];
$slot_edit_context = null;
$is_reschedulable = null;
$errors = [];
$booking_context = ['enabled'=>in_array($scenario,['dynamic','unavailable'],true),'schema_ready'=>$scenario!=='unavailable','providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor']],'chair_options'=>['Column A','Column B']];
if ($scenario === 'edit') {
    $appointment = ['chair_name'=>'Historical column','duration'=>45];
} elseif ($scenario === 'edit-dynamic') {
    $appointment = ['id'=>12,'patient_id'=>5,'appointment_date'=>'2026-12-07','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation','provider_user_id'=>11,'chair_name'=>'Synthetic Doctor','notes'=>'Existing note'];
    $booking_context = ['enabled'=>true,'schema_ready'=>true,'providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor'],['user_id'=>12,'name'=>'Other Doctor']],'chair_options'=>[]];
    $slot_edit_context = str_repeat('a', 64);
    $is_reschedulable = true;
} elseif ($scenario === 'edit-unassigned') {
    $appointment = ['id'=>13,'patient_id'=>5,'appointment_date'=>'2026-12-07','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation','provider_user_id'=>null,'chair_name'=>'Legacy room','notes'=>'Unassigned note'];
    $booking_context = ['enabled'=>true,'schema_ready'=>true,'providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor']],'chair_options'=>[]];
    $slot_edit_context = str_repeat('b', 64);
    $is_reschedulable = true;
} elseif ($scenario === 'edit-unavailable') {
    $appointment = ['id'=>14,'patient_id'=>5,'appointment_date'=>'2026-12-07','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation','provider_user_id'=>11,'chair_name'=>'Synthetic Doctor','notes'=>'Inactive provider note'];
    $booking_context = ['enabled'=>true,'schema_ready'=>true,'providers'=>[],'chair_options'=>[]];
    $slot_edit_context = str_repeat('c', 64);
    $is_reschedulable = true;
} elseif ($scenario === 'edit-locked') {
    $appointment = ['id'=>15,'patient_id'=>5,'appointment_date'=>'2026-11-09','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation','provider_user_id'=>11,'chair_name'=>'Synthetic Doctor','notes'=>'Locked note'];
    $booking_context = ['enabled'=>true,'schema_ready'=>true,'providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor']],'chair_options'=>[]];
    $slot_edit_context = null;
    $is_reschedulable = false;
} elseif ($scenario === 'edit-locked-legacy-empty') {
    $appointment = ['id'=>17,'patient_id'=>5,'appointment_date'=>'2026-11-15','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation','provider_user_id'=>null,'chair_name'=>null,'notes'=>'Locked legacy empty chair'];
    $booking_context = ['enabled'=>false,'schema_ready'=>false,'providers'=>[],'chair_options'=>['Column A','Column B']];
    $slot_edit_context = null;
    $is_reschedulable = false;
} elseif ($scenario === 'edit-legacy') {
    $appointment = ['id'=>16,'patient_id'=>5,'appointment_date'=>'2026-12-07','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation','provider_user_id'=>null,'chair_name'=>'Column A','notes'=>'Legacy chair note'];
    $booking_context = ['enabled'=>false,'schema_ready'=>true,'providers'=>[],'chair_options'=>['Column A','Column B']];
    $slot_edit_context = str_repeat('d', 64);
    $is_reschedulable = true;
} elseif (in_array($scenario, ['create-dynamic','create-only'], true)) {
    $requested_date = '2026-12-07';
    $booking_context = ['enabled'=>true,'schema_ready'=>true,'providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor']],'chair_options'=>[]];
} elseif ($scenario === 'create-procedure') {
    $clinic_today = '2026-12-07';
    $requested_date = '2026-12-07';
    $clinical_procedure_id = 44;
    $booking_context = ['enabled'=>true,'schema_ready'=>true,'providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor']],'chair_options'=>[]];
} elseif ($scenario === 'create-errors') {
    $resumed_booking = str_repeat('a', 48);
    $selected_patient = ['id'=>5, 'first_name'=>'Test', 'last_name'=>'Patient', 'phone'=>''];
    $requested_date = '2026-12-07';
    $duration_prefill = 45;
    $appointment_type_prefill = 'consultation';
    $provider_id_prefill = 11;
    $notes_prefill = 'Preserved old note';
    $booking_context = ['enabled'=>true,'schema_ready'=>true,'providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor']],'chair_options'=>[]];
    $errors = ['appointment_time' => 'The appointment_time field is required.'];
}
$studioIcon = static fn(string $name) => '';
$bookingIntake = $scenario === 'clinic-registration';
if (in_array($scenario,['clinic-registration','clinic-create','clinic-multiple','clinic-edit','clinic-locked'],true)) {
    $editing=in_array($scenario,['clinic-edit','clinic-locked'],true);
    $booking_context=['enabled'=>true,'mode'=>'clinic_only','schema_ready'=>true,'providers'=>[['user_id'=>11,'name'=>'Synthetic Doctor']],
        'rooms'=>[['id'=>31,'name'=>'غرفة ١'],['id'=>32,'name'=>'Room two']], 'chair_options'=>[]];
    if ($scenario==='clinic-registration') $booking_context['providers'][0]['preferred_room_id']=32;
    if ($scenario==='clinic-create') $booking_context['rooms']=[$booking_context['rooms'][0]];
    if ($scenario==='clinic-multiple') $booking_context['providers'][]=['user_id'=>12,'name'=>'Other Doctor'];
    if ($editing) {
        $appointment=['id'=>40,'patient_id'=>5,'appointment_date'=>'2026-12-07','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation',
            'provider_user_id'=>11,'chair_name'=>'Original doctor','room_id'=>31,'room_name_snapshot'=>'Original room','notes'=>'Preserved'];
        $slot_edit_context=str_repeat('a',64);$is_reschedulable=true;
    }
    if ($scenario==='clinic-locked') { $booking_context['providers']=[];$booking_context['rooms']=[];$is_reschedulable=false;$slot_edit_context=null; }
}

if (!isset($booking_context['rooms'])) {
    $booking_context['rooms'] = [['id'=>31, 'name'=>'Room one']];
    if ($scenario === 'reentry') {
        $booking_context['rooms'][] = ['id'=>32, 'name'=>'Room two'];
        $resumed_booking = str_repeat('a', 48);
        $room_id_prefill = 32;
    }
    if ($editing && !in_array($scenario, ['edit', 'edit-legacy', 'edit-locked-legacy-empty'], true)) {
        $appointment['room_id'] = 31;
    }
}
if (in_array($scenario,['setup-both','setup-reader','setup-doctor'],true)) $booking_context['providers']=[];
if (in_array($scenario,['setup-both','setup-reader','setup-room'],true)) $booking_context['rooms']=[];
?><!doctype html><html lang="<?= $locale ?>" dir="<?= $locale==='ar'?'rtl':'ltr' ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><?php foreach(['studio','studio-theme','studio-scale','studio-forms','studio-care'] as $css): ?><link rel="stylesheet" href="/assets/css/<?= $css ?>.css"><?php endforeach; ?></head><body class="studio"><main style="padding:16px"><form class="studio-form booking-form"><?php require APPPATH.'Views/appointment/partials/studio_booking_fields.php'; ?></form></main></body></html>
