<?php
// Render the native dayboard and booking dialog against one synthetic day.
if (PHP_SAPI !== 'cli') exit(2);
$argv[2] = 'dynamic';
ob_start();
require __DIR__ . '/BookingPresenter.php';
ob_end_clean();
$booking_context = [
    'queue_ready' => true,
    'rooms' => [['id'=>7, 'name'=>'A'], ['id'=>8, 'name'=>'A']],
    'providers' => [['user_id'=>11, 'name'=>'Clinician']],
];
$selected_date = '2026-12-30';
$allow_room_view = true;
$v4Can = static fn($module, $action) => in_array($action, ['view','create','edit'], true);
$appointments = [];
foreach ([7,8,99,0] as $id) {
    $appointments[] = [
        'id'=>$id+1, 'room_id'=>$id, 'room_name_snapshot'=>'Former',
        'first_name'=>'Synthetic', 'last_name'=>'Patient', 'appointment_time'=>'09:00:00',
        'appointment_date'=>$selected_date, 'provider_user_id'=>11,
    ];
}
function current_url($object) {
    return new class { public function __toString() { return 'https://synthetic.invalid/'; } };
}
$bookingReturnTo = 'appointment/calendar?date=' . $selected_date;
$clinic_today = $selected_date;
$hasPatientIntake = true;
require APPPATH . 'Views/appointment/partials/doctor_dayboard.php';
require APPPATH . 'Views/appointment/partials/studio_create_dialog.php';
