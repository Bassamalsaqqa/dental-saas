<?php helper('asset'); include APPPATH . 'Views/layouts/partials/view_permissions.php'; include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?php
$canReadVisits = $v4Can('appointments', 'view');
$showGrid = $canReadVisits && ($calendar_mode ?? '') === 'grid';
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><?php if ($showGrid): ?><link rel="stylesheet" href="<?= base_url('assets/vendor/fullcalendar-5.11.3/main.min.css') ?>"><?php endif ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-calendar.css') ?>?v=<?= esc(asset_version('assets/css/studio-calendar.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$calendarWorkingHours = is_array($workingHours ?? null) ? $workingHours : [];
$isRtl = !empty($is_rtl) || (service('request')->getLocale() === 'ar');
$chosenDate = $selected_date ?? $clinic_today ?? date('Y-m-d');
$day = new DateTimeImmutable($chosenDate);
$calendarFilters = [
    'date' => $chosenDate, 'status' => $selected_status ?? '', 'type' => $selected_type ?? '',
    'search_ref' => $search_ref ?? '', 'mode' => $showGrid ? 'grid' : '',
];
$calendarTarget = static function (array $changes = [], string $path = 'appointment/calendar') use ($calendarFilters): string {
    $filters = array_filter($changes + $calendarFilters, static fn(string $value): bool => $value !== '');
    return $path . '?' . http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
};
$returnToContext = $calendarTarget();
$calendarUrl = static fn(array $changes = []): string => esc(base_url($calendarTarget($changes)), 'attr');
$hasFilters = $calendarFilters['status'] !== '' || $calendarFilters['type'] !== '' || $calendarFilters['search_ref'] !== '';

$normalizeCalendarTime = static function ($value, string $fallback): string {
    $raw = trim((string) $value);
    if ($raw === '') {
        $raw = $fallback;
    }

    if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $raw) === 1) {
        [$hour, $minute, $second] = array_pad(explode(':', $raw), 3, '00');
        $hour = max(0, min(23, (int) $hour));
        $minute = max(0, min(59, (int) $minute));
        $second = max(0, min(59, (int) $second));
        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }

    $timestamp = strtotime('1970-01-01 ' . $raw);
    if ($timestamp === false) {
        $timestamp = strtotime('1970-01-01 ' . $fallback);
    }

    return $timestamp === false ? $fallback . ':00' : date('H:i:s', $timestamp);
};

$calendarTimeToSeconds = static function (string $time): int {
    [$hour, $minute, $second] = array_map('intval', explode(':', $time));
    return ($hour * 3600) + ($minute * 60) + $second;
};

$calendarSecondsToDuration = static function (int $seconds): string {
    if ($seconds >= 86400) {
        return '24:00:00';
    }

    $seconds = max(0, min(86399, $seconds));
    return gmdate('H:i:s', $seconds);
};

$calendarWorkingStart = $normalizeCalendarTime($calendarWorkingHours['start'] ?? '09:00', '09:00');
$calendarWorkingEnd = $normalizeCalendarTime($calendarWorkingHours['end'] ?? '17:00', '17:00');
$calendarWorkingStartSeconds = $calendarTimeToSeconds($calendarWorkingStart);
$calendarWorkingEndSeconds = $calendarTimeToSeconds($calendarWorkingEnd);

if ($calendarWorkingEndSeconds <= $calendarWorkingStartSeconds) {
    $calendarWorkingStart = '09:00:00';
    $calendarWorkingEnd = '17:00:00';
    $calendarWorkingStartSeconds = 9 * 3600;
    $calendarWorkingEndSeconds = 17 * 3600;
}

$calendarSlotMin = $calendarSecondsToDuration($calendarWorkingStartSeconds - 3600);
$calendarSlotMax = $calendarSecondsToDuration($calendarWorkingEndSeconds + 3600);
if ($calendarTimeToSeconds($calendarSlotMax === '24:00:00' ? '23:59:59' : $calendarSlotMax) <= $calendarTimeToSeconds($calendarSlotMin)) {
    $calendarSlotMin = '08:00:00';
    $calendarSlotMax = '18:00:00';
}

$rawWorkingDays = $calendarWorkingHours['days'] ?? ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'];
if (is_string($rawWorkingDays)) {
    $decodedDays = json_decode($rawWorkingDays, true);
    $rawWorkingDays = is_array($decodedDays) ? $decodedDays : preg_split('/\s*,\s*/', $rawWorkingDays);
}
if (!is_array($rawWorkingDays) || $rawWorkingDays === []) {
    $rawWorkingDays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'];
}

$calendarDayMap = [
    'sunday' => 0,
    'monday' => 1,
    'tuesday' => 2,
    'wednesday' => 3,
    'thursday' => 4,
    'friday' => 5,
    'saturday' => 6,
];
$calendarBusinessDays = array_values(array_unique(array_map(
    static fn($day) => $calendarDayMap[strtolower(trim((string) $day))] ?? 1,
    $rawWorkingDays
)));
$calendarStats = is_array($stats ?? null) ? $stats : [];
$calendarTodayCount = (int) ($calendarStats['today_appointments'] ?? 0);
$calendarUpcomingCount = (int) ($calendarStats['upcoming_appointments'] ?? 0);
$calendarCompletedCount = (int) ($calendarStats['completed_appointments'] ?? 0);
$calendarCancelledCount = (int) ($calendarStats['cancelled_appointments'] ?? 0);
$calendarWorkHoursLabel = substr($calendarWorkingStart, 0, 5) . ' - ' . substr($calendarWorkingEnd, 0, 5);

$bookingContext = $booking_context ?? null;
if ($bookingContext === null && class_exists(\App\Services\ProviderDirectoryService::class)) {
    $activeClinicId = function_exists('session') ? (int) (session('active_clinic_id') ?? 0) : 0;
    $bookingContext = \App\Services\ProviderDirectoryService::bookingContextForView($activeClinicId);
}
$dynamicMode = !empty($bookingContext['enabled']);
// A setup token belongs to the date it was issued for. Issue it on the selected date's page.
$quickBooking = !$showGrid || (!empty($bookingContext['providers']) && !empty($bookingContext['rooms'])
    && empty($bookingContext['unavailable']) && ($bookingContext['schema_ready'] ?? true));
?>
<header class="page-title-row calendar-heading">
    <h1><?= esc(lang('UI.appointmentCalendarTitle')) ?></h1>
    <nav>
        <?php if ($canReadVisits): ?>
            <a class="button secondary" data-calendar-list href="<?= esc(base_url($calendarTarget(['type'=>'','mode'=>''], 'appointments')), 'attr') ?>"><?= esc(lang('Studio.calendarVisitList')) ?></a>
            <a class="button secondary" data-calendar-mode href="<?= $calendarUrl(['mode' => $showGrid ? '' : 'grid']) ?>"><?= esc(lang($showGrid ? 'Studio.calendarByDoctor' : 'Studio.calendarGrid')) ?></a>
        <?php endif ?>
        <?php if ($v4Can('appointments','create')): ?>
            <a class="button primary" data-calendar-book <?= $quickBooking ? 'data-booking-create-open' : '' ?> href="<?= esc(workflow_context_url('appointment/create?date='.$chosenDate, $returnToContext), 'attr') ?>"><?= $studioIcon('plus') ?><?= esc(lang('Studio.deskBook')) ?></a>
        <?php endif ?>
    </nav>
</header>
<section class="calendar-workspace">
    <?php if (!empty($search_expired)): ?><p class="form-notice" role="status"><?= esc(lang('Studio.visitSearchExpired')) ?></p><?php endif ?>
    <?php if (session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif ?>
    <form class="calendar-search" method="post" action="<?= base_url('appointment/calendar/filter') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
        <?php if ($showGrid): ?><input type="hidden" name="mode" value="grid"><?php endif ?>
        <div class="calendar-switch-day">
            <a class="button secondary" data-calendar-prev href="<?= $calendarUrl(['date'=>$day->modify('-1 day')->format('Y-m-d')]) ?>"><?= esc(lang('Studio.previous')) ?></a>
            <label class="sr-only" for="calendar-date"><?= esc(lang('Studio.calendarEditDate')) ?></label>
            <input id="calendar-date" name="date" type="date" value="<?= esc($chosenDate,'attr') ?>" required dir="ltr">
            <a class="button secondary" data-calendar-next href="<?= $calendarUrl(['date'=>$day->modify('+1 day')->format('Y-m-d')]) ?>"><?= esc(lang('Studio.next')) ?></a>
            <button class="button secondary" type="submit"><?= esc(lang('Studio.calendarShowDay')) ?></button>
            <?php if (!empty($clinic_today)): ?>
                <a class="button secondary" href="<?= $calendarUrl(['date'=>$clinic_today]) ?>"><?= esc(lang('Studio.today')) ?></a>
            <?php endif ?>
        </div>
        <div id="calendar-filter-panel" role="group" aria-label="<?= esc(lang('Studio.calendarFilterShort'), 'attr') ?>">
            <div class="calendar-filters">
                <div class="form-field">
                    <label for="calendarSearchFilter"><?= esc(lang($showGrid ? 'Studio.calendarGridSearch' : 'Studio.calendarSearchBy')) ?></label>
                    <input type="search" id="calendarSearchFilter" name="search" maxlength="200" dir="auto" value="<?= esc($search_term ?? '','attr') ?>" autocomplete="off">
                </div>
                <div class="form-field">
                    <label for="calendarStatusFilter"><?= esc(lang('UI.appointmentStatusLabel')) ?></label>
                    <select id="calendarStatusFilter" name="status">
                        <option value=""><?= esc(lang('UI.appointmentAllStatuses')) ?></option>
                        <?php foreach (\App\Libraries\AppointmentLabels::filters(\App\Libraries\AppointmentLabels::deskStages(), $calendarFilters['status']) as $status => $label): ?>
                            <option value="<?= $status ?>" <?= $calendarFilters['status'] === $status ? 'selected' : '' ?>><?= esc($label) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="calendarTypeFilter"><?= esc(lang('UI.appointmentTypeLabel')) ?></label>
                    <select id="calendarTypeFilter" name="type">
                        <option value=""><?= esc(lang('UI.appointmentViewAll')) ?></option>
                        <?php foreach (['consultation','treatment','follow_up','emergency','cleaning','checkup'] as $type): ?>
                            <option value="<?= $type ?>" <?= $calendarFilters['type'] === $type ? 'selected' : '' ?>><?= esc(lang('Studio.type_'.$type)) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
                <div class="calendar-apply">
                    <button type="submit" class="button primary"><?= esc(lang('Studio.filter')) ?></button>
                    <a id="calendarClearFilters" class="button secondary" href="<?= $calendarUrl(['search_ref'=>'', 'status'=>'', 'type'=>'']) ?>"><?= esc(lang('UI.appointmentClearAction')) ?></a>
                </div>
            </div>
        </div>
    </form>
    <?php if ($showGrid): ?>
        <p id="calendar-search-warning" role="status" class="form-notice" hidden><?= esc(lang('Studio.visitSearchUnsaved')) ?></p>
        <div id="calendar-grid" hidden>
            <div class="calendar-feedback">
                <button type="button" id="calendar-refresh" class="button secondary"><?= esc(lang('Studio.calendarRefresh')) ?></button>
                <span id="loading-indicator" class="hidden" role="status"><?= esc(lang('UI.appointmentLoadingAppointments')) ?></span>
                <div id="calendar-error" class="form-notice form-notice--error" role="alert" hidden>
                    <span></span>
                    <button id="calendar-retry" type="button" class="button secondary"><?= esc(lang('Studio.calendarRetry')) ?></button>
                </div>
            </div>
            <div id="calendar" aria-label="<?= esc(lang('UI.appointmentCalendarTitle'),'attr') ?>"></div>
        </div>
        <div class="form-notice" id="calendar-fallback">
            <?= esc(lang('Studio.calendarGridFailed')) ?>
            <a class="button secondary" href="<?= $calendarUrl() ?>"><?= esc(lang('Studio.calendarRetry')) ?></a>
        </div>
    <?php endif ?>
</section>
<div id="calendar-daily">
    <?= view('appointment/partials/doctor_dayboard', [
        'appointments'=>$dayboard_appointments ?? $appointments ?? [], 'selected_date'=>$chosenDate,
        'booking_context'=>$bookingContext, 'calendar_return'=>$returnToContext,
        'calendar_filtered'=>$hasFilters, 'allow_room_view'=>true,
    ]) ?>
</div>
<details id="calendar-context-panel" class="calendar-context-disclosure">
    <summary><?= esc(lang('Studio.calendarDaySummary')) ?><bdi dir="ltr"><?= esc($calendarWorkHoursLabel) ?></bdi></summary>
    <div class="calendar-context">
        <?php foreach ([
            ['UI.appointmentTodaySchedule',$calendarTodayCount],
            ['Studio.calendarUpcomingScheduled',$calendarUpcomingCount],
            ['Studio.calendarCompletedAllTime',$calendarCompletedCount],
            ['Studio.calendarCancelledAllTime',$calendarCancelledCount],
        ] as [$key,$total]): ?>
            <div><span><?= esc(lang($key)) ?></span><strong><?= $total ?></strong></div>
        <?php endforeach ?>
    </div>
</details>
<?php if ($showGrid): ?>
<dialog id="appointmentCalendarDetailsModal" class="calendar-details" aria-labelledby="appointmentCalendarDetailsTitle"><header><div><h2 id="appointmentCalendarDetailsTitle"><?= esc(lang('UI.appointmentDetails')) ?></h2><p id="appointmentCalendarDetailsSubtitle"></p></div><button class="icon-button" type="button" data-calendar-details-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="calendar-details-body"><section class="calendar-visit-time"><strong id="appointmentCalendarDetailsTime" dir="ltr"></strong><span id="appointmentCalendarDetailsDate"></span><span id="appointmentCalendarDetailsStatus"></span></section><dl class="calendar-details-facts"><?php foreach(['Patient'=>'appointmentPatientInfo','Type'=>'appointmentTypeLabel','Duration'=>'appointmentDurationLabel','Doctor'=>'appointmentDoctorLabel','BookedBy'=>'appointmentBookedByLabel'] as $key=>$label): ?><div><dt><?= esc(lang('UI.'.($key==='Doctor'&&!$dynamicMode?'appointmentChairLabel':$label))) ?></dt><dd id="appointmentCalendarDetails<?= $key ?>"></dd></div><?php endforeach; ?><div><dt><?= esc(lang('ClinicRooms.required')) ?></dt><dd id="appointmentCalendarDetailsRoom"></dd></div></dl></div><footer><a id="appointmentCalendarDetailsOpenLink" class="button primary" href="#"><?= esc(lang('UI.appointmentDetails')) ?></a><?php if($v4Can('patients','view')): ?><a id="appointmentCalendarDetailsPatientLink" class="button secondary" href="#"><?= esc(lang('Studio.openPatientFile')) ?></a><?php endif; ?><?php if($v4Can('appointments','edit')): ?><a id="appointmentCalendarDetailsEditLink" class="button secondary" href="#"><?= esc(lang('UI.appointmentEdit')) ?></a><?php endif; ?><button class="button secondary" type="button" data-calendar-details-close><?= esc(lang('Studio.close')) ?></button></footer></dialog>
<?php endif ?>
<?php if ($quickBooking): ?>
<?= view('appointment/partials/studio_create_dialog',array_merge($this->getData(),['studioIcon'=>$studioIcon,'booking_context'=>$bookingContext,'bookingReturnTo'=>$returnToContext])) ?>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-dayboard.js') ?>?v=<?= esc(asset_version('assets/js/studio-dayboard.js')) ?>" defer></script>
<?php if ($showGrid): ?>
<script src="<?= base_url('assets/vendor/fullcalendar-5.11.3/main.min.js') ?>"></script>
<?php if (service('request')->getLocale() === 'ar'): ?>
<script src="<?= base_url('assets/vendor/fullcalendar-5.11.3/ar.js') ?>"></script>
<?php endif ?>
<?php include APPPATH.'Views/appointment/partials/calendar_runtime.php'; ?>
<?php endif ?>
<?= $this->endSection() ?>
