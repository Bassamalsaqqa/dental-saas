<?php
declare(strict_types=1);

// Real schedule policy, revision and EN/AR views. No app bootstrap or DB.
use App\Services\AppointmentRebooking;
use App\Services\AppointmentStageReview;
use App\Services\AppointmentVisitStageService;
use App\Services\ClinicScheduleAvailabilityService;

if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2).'/app/');
foreach (['Services/AppointmentRebooking','Services/AppointmentRecoveryQueueService','Services/AppointmentStageReview','Services/AppointmentVisitStageService',
    'Services/StagedEvidenceSchema','Services/AppointmentEffectiveSchedule','Services/ClinicSchedulingSettings',
    'Services/ClinicTemporalPolicyService','Services/ClinicScheduleAvailabilityService','Libraries/AppointmentLabels',
    'Libraries/RecordRevision','Libraries/AppointmentRoomLabel','Libraries/ProviderDisplayLabel'] as $file) {
    require APPPATH . $file . '.php';
}
set_error_handler(static fn($level, $message) => throw new ErrorException($message));
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function lang($key) {
    static $labels = [];
    [$group, $field] = explode('.', $key, 2);
    $locale = $GLOBALS['locale'];
    $labels[$locale][$group] ??= require APPPATH."Language/$locale/$group.php";
    return $labels[$locale][$group][$field] ?? throw new RuntimeException($key);
}
function session($key) { return null; }
function helper() {}
function view() { return ''; }
function asset_version() { return 'local'; }
function csrf_field() { return ''; }
function base_url($path) { return '/'.$path; }
function workflow_cancel($path, $target) { return '/'.$target; }
function workflow_back($path, $target) { return '/'.$target; }
function workflow_context_url($path, $target) { return '/'.$path.(str_contains($path, '?') ? '&' : '?').'return_to='.rawurlencode($target); }
function formatTime($value) { return substr($value, 0, 5); }
function formatDate($value) { return $value; }
function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function has_permission($module, $action) {
    return $module === 'appointments' && ($action === 'view' || ($action === 'edit' && !empty($GLOBALS['walkIn'])) || ($action === 'create' && $GLOBALS['canCreate']));
}

$original = ['id'=>17, 'appointment_id'=>'A17', 'clinic_id'=>8, 'patient_id'=>35, 'status'=>'cancelled',
    'appointment_date'=>'2027-05-09', 'appointment_time'=>'10:30:00', 'duration'=>45, 'appointment_type'=>'checkup',
    'provider_user_id'=>2, 'room_id'=>31, 'chair_name'=>'Dr <Test>', 'room_name_snapshot'=>'Room',
    'notes'=>'private text', 'clinical_procedure_id'=>101, 'examination_id'=>20];
$now = new DateTimeImmutable('2027-05-08 11:01', new DateTimeZone('Asia/Jerusalem'));
$source = AppointmentStageReview::effective($original, ['revision'=>3, 'appointment_time'=>'11:15:00']);
$draft = AppointmentRebooking::draft($source, $now);
check((new AppointmentVisitStageService())->allowedNext('cancelled') === [], 'Cancellation stays terminal');
check($draft['appointment_time'] === '11:15:00' && $draft['appointment_date'] === '2027-05-09', 'Effective future slot');
check(!array_intersect(['notes','clinical_procedure_id','examination_id','status','chair_name'], array_keys($draft)), 'No history copied');
check(AppointmentRebooking::matches($source, 8, $draft), 'Locked source matches reviewed visit');
check(!AppointmentRebooking::matches($source, 9, $draft) && !AppointmentRebooking::matches(null, 8, $draft), 'Scope');
foreach (['schedule_revision'=>4,'deleted_at'=>'2027-05-08','status'=>'scheduled','patient_id'=>36,'room_id'=>52,'notes'=>'edited'] as $key=>$value) {
    check(!AppointmentRebooking::matches([$key=>$value] + $source, 8, $draft), "Changed $key");
}
foreach (['patient_id'=>2, 'clinical_procedure_id'=>101, 'rebook_from'=>18,'rebook_revision'=>[]] as $key=>$value) {
    check(!AppointmentRebooking::matches($source, 8, [$key=>$value] + $draft), "Rejected $key");
}
foreach (['completed','in_chair','checkout','arrived','ready','confirmed','scheduled'] as $stage) {
    check(!AppointmentRebooking::eligible(['status'=>$stage] + $source, 8), "Ineligible $stage");
}
foreach ([['appointment_date'=>'2027-05-07'], ['appointment_time'=>'25:00'], ['status'=>'no_show']] as $change) {
    $later = AppointmentRebooking::draft($change + $source, $now);
    check(!isset($later['appointment_time']) && $later['appointment_date'] === '2027-05-08', 'Choose a fresh future time');
}
foreach ([[2,32,2,true], [3,31,2,true], [3,32,1,true], [3,32,2,false]] as [$doctor,$room,$capacity,$blocked]) {
    $occupied = ['provider_user_id'=>$doctor,'room_id'=>$room] + $source;
    check(ClinicScheduleAvailabilityService::conflicts([$occupied], $draft['appointment_date'], '11:15',
        45, $now->getTimezone(), 2, 31, $capacity) === $blocked, 'Doctor, room and capacity conflict');
}

$renderer = new class {
    function extend() {}
    function section() {}
    function endSection() {}
    function render(string $page, array $appointment, array $draft, ?array $replacement_visit = null): string {
        if (!empty($GLOBALS['walkIn'])) {
            $booking_retry = ['draft'=>['walk_in'=>'1'], 'message'=>'Studio.walkInHours', 'errors'=>['walk_in'=>true]];
        } else {
            $rebook_source = $appointment;
        }
        $next_booking = ['id'=>22, 'appointment_date'=>'2027-05-12','appointment_time'=>'12:15'];
        $return_to = 'dashboard';
        $booking_context = ['queue_ready'=>!empty($GLOBALS['queueReady']), 'providers'=>[['user_id'=>2,'name'=>'Test']], 'rooms'=>[['id'=>31,'name'=>'Room']]];
        $selected_patient = ['id'=>35,'first_name'=>'Synthetic','last_name'=>'Patient','patient_id'=>'P35','phone'=>'123'];
        $clinic_today = '2027-05-08';
        $requested_date = $draft['appointment_date'];
        $requested_time = $draft['appointment_time'];
        $appointment_type_prefill = $draft['appointment_type'];
        $duration_prefill = $draft['duration'];
        $provider_id_prefill = $draft['provider_user_id'];
        $room_id_prefill = $draft['room_id'];
        if ($page === 'create') unset($appointment);
        if ($page === 'partials/visit_list') {
            include APPPATH.'Views/layouts/partials/view_permissions.php';
            include APPPATH.'Views/layouts/partials/studio_icons.php';
            $recent = true;
            $canBook = $GLOBALS['canCreate'];
            $appointments = [$appointment];
            $listReturn = 'appointments';
            $stageLabels = \App\Libraries\AppointmentLabels::stages();
            $page = 1;
            $hasMore = false;
            ob_start();
            require APPPATH.'Views/appointment/partials/visit_list.php';
            return ob_get_clean();
        }
        ob_start();
        require APPPATH."Views/appointment/$page.php";
        return ob_get_clean();
    }
};
foreach (['en','ar'] as $locale) {
    $canCreate = false;
    check(!str_contains($renderer->render('show', $source, $draft), 'rebook_from='), 'View alone cannot rebook');
    $replacement = ['id'=>22,'appointment_date'=>'2027-05-12','appointment_time'=>'12:15','status'=>'scheduled'];
    foreach ([false, true] as $canCreate) {
        $review = $renderer->render('show', $source, $draft, $replacement);
        check(!str_contains($review, 'rebook_from=') && str_contains($review, lang('AppointmentRebooking.review'))
            && str_contains($review, '/appointment/22?return_to=appointment%2F17') && str_contains($review, 'aria-describedby="replacement-visit"') && str_contains($review, '2027-05-12 · 12:15'), 'Review existing visit');
        $list = $renderer->render('partials/visit_list', $source, $draft);
        check(str_contains($list, 'rebook_from=17') === $canCreate, 'Guard list replacement');
        $another = $renderer->render('partials/visit_list', ['next_appointment'=>$replacement] + $source, $draft);
        check(!str_contains($another, 'rebook_from=') && str_contains($another, 'create?patient_id=35') === $canCreate,
            'Deliberate additional visit remains an ordinary booking');
    }
    $canCreate = true;
    check(str_contains($renderer->render('show', $source, $draft), 'rebook_from=17&amp;return_to=dashboard'), 'Return to Today');
    $html = $renderer->render('create', $source, $draft);
    foreach (['name="rebook_from" value="17"', $draft['rebook_revision'], 'name="patient_id" value="35"', 'P35',
        'Dr &lt;Test&gt;', 'href="/appointment/22"', '"requiresUpcoming":true', '"selectedTime":"11:15"',
        'value="45" list="duration-presets"', lang('AppointmentRebooking.title'), lang('AppointmentRebooking.explain')] as $needle) {
        check(str_contains($html, $needle), "Missing $locale $needle");
    }
    $refresh = static function (string $visitDestination): string {
        $walk_in_resources = ['state'=>'busy', 'providers'=>[], 'rooms'=>[], 'free'=>['providers'=>0,'rooms'=>0]];
        ob_start();
        include APPPATH.'Views/appointment/partials/walk_in_chair.php';
        $html = html_entity_decode(ob_get_clean());
        check(str_contains($html, 'id="assign-chair" tabindex="-1"'), 'Refresh destination receives focus');
        check(preg_match('~href="([^"]+#assign-chair)"~', $html, $match) === 1, 'Refresh GET link');
        return $match[1];
    };
    foreach (['appointment/17','appointment/17?return_to=dashboard'] as $destination) {
        $url = $refresh($destination);
        check($url !== $refresh($destination), 'Every refresh needs a fresh visit URL');
        parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
        check(parse_url($url, PHP_URL_PATH) === '/appointment/17' && isset($parameters['availability']), 'Same visit');
        unset($parameters['availability']);
        check($parameters === (str_contains($destination,'?') ? ['return_to'=>'dashboard'] : []), 'Keep only the return context');
    }
    check(lang('Studio.walkInSaved') !== lang('Studio.walkInArrived'), 'Direct arrival differs from queue entry');
    $walkIn = true;
    $arrival = $renderer->render('create', $source, $draft);
    $queueReady = true;
    $queued = $renderer->render('create', $source, $draft);
    $queueReady = $walkIn = false;
    check(str_contains($arrival, 'data-save="'.lang('Studio.recordArrival').'"')
        && str_contains($queued, 'data-save="'.lang('Studio.queueNow').'"'), "Queue-specific save action $locale");
    check(str_contains($arrival, lang('Studio.walkInHours')) && str_contains($arrival, 'id="bookingWalkIn"')
        && str_contains($arrival, 'href="#bookingWalkIn">'.lang('Studio.walkIn').'</a>')
        && !str_contains($arrival, 'href="#appointmentTime"'), "Walk-in recovery $locale");
    check(!str_contains($html, 'private text') && !str_contains($html, 'data-studio-patient-picker'), 'Fixed patient and no notes transfer');
}
echo "Guided rebooking policy and EN/AR views passed.\n";
