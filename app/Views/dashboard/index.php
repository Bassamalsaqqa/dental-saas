<?php helper('asset'); include APPPATH.'Views/layouts/partials/view_permissions.php'; include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-dashboard.css') ?>?v=<?= esc(asset_version('assets/css/studio-dashboard.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$studioVisits = [];
foreach (($today_routing['groups'] ?? []) as $rows) {
    foreach ($rows as $row) {
        $studioVisits[] = $row;
    }
}
usort($studioVisits, static fn($a, $b) => strcmp((string)($a['appointment_time'] ?? ''), (string)($b['appointment_time'] ?? '')));

$studioUpcoming = $upcoming_appointments ?? [];
$studioCompleted = (int) ($today_routing['completed_count'] ?? 0);
$studioCompletedOnly = !$studioVisits && $studioCompleted > 0;
$studioCanViewPatients = $v4Can('patients', 'view');
$studioCanBook = $v4Can('appointments', 'create') && empty($dashboard_unavailable);
$deskContext = $booking_context ?? null;
$bookingOffline = $studioCanBook && is_array($deskContext)
    && (!empty($deskContext['unavailable']) || (isset($deskContext['schema_ready']) && !$deskContext['schema_ready'])
        || !is_array($deskContext['providers'] ?? null) || !is_array($deskContext['rooms'] ?? null));
$showSetup = $studioCanBook && !$bookingOffline && is_array($deskContext)
    && (!$deskContext['providers'] || !$deskContext['rooms']);
$openBooking = $studioCanBook && !$showSetup && !$bookingOffline;
$studioInitialTab = !$studioCompletedOnly && empty($studioVisits) && !empty($studioUpcoming) ? 'upcoming' : 'today';
$studioCanVisits = !empty($can_route_appointments);
$studioCanEditVisits = $studioCanVisits && $v4Can('appointments', 'edit');

$studioStageLabels = \App\Libraries\AppointmentLabels::deskStages();

$studioActionArrival = lang('UI.appointmentActionArrival');
$studioActionStartVisit = lang('UI.appointmentActionStartVisit');
$finishCare = lang('Studio.finishCare');
$studioActionView = lang('UI.appointmentActionView');

// Only these stages have a one-step action. Checkout needs the existing completion review.
$nextActions = [
    'arrived' => $studioActionArrival,
    'in_chair' => $studioActionStartVisit,
    'checkout' => $finishCare,
];
$day = new DateTimeImmutable($clinic_today ?? 'today');
$arabic = ($locale ?? '') === 'ar';
$dayLocale = $arabic ? 'ar_PS@numbers=latn' : 'en';
$dayHeading = IntlDateFormatter::formatObject($day, $arabic ? 'EEEE، d MMMM y' : 'EEEE, d MMMM y', $dayLocale);
$visitTypes = [];
$waitingStages = ['arrived', 'ready'];

$studioDocs = $clinical_documentation_queue ?? [];
$studioRecovery = $appointment_recovery_queue ?? [];
$studioAccepted = $accepted_treatment_queue ?? [];
$studioUpcomingFailed = $studioCanVisits && !isset($upcoming_appointments);
$renderUnavailable = static function (): void { ?>
  <div class="form-notice form-notice--error" role="alert">
    <p><?= esc(lang('Studio.listFailed')) ?></p>
    <a class="button secondary" href="<?= esc(base_url('dashboard'), 'attr') ?>"><?= esc(lang('Studio.retry')) ?></a>
  </div>
<?php };
?>

<div class="dashboard-workspace">
  <header class="dashboard-header page-title-row">
    <div class="dashboard-title-group">
      <div>
        <h1><?= esc(lang('Studio.clinicWork')) ?></h1>
        <div class="dashboard-date">
          <time datetime="<?= $day->format('Y-m-d') ?>"><?= esc($dayHeading) ?></time>
        </div>
      </div>
    </div>
    <div class="dashboard-actions-group heading-actions">
      <?php if ($openBooking): ?>
        <a class="dashboard-btn-primary button primary" data-booking-create-open href="<?= base_url('appointment/create?return_to=dashboard') ?>">
          <?= $studioIcon('plus') ?>
          <span><?= esc(lang('Studio.deskBook')) ?></span>
        </a>
      <?php endif ?>
      <?php if ($v4Can('patients', 'create')): ?>
        <a class="dashboard-btn-secondary button secondary" data-patient-create-open href="<?= base_url('patient/create?return_to=dashboard') ?>">
          <?= $studioIcon('people') ?>
          <span><?= esc(lang('Studio.deskNewPatient')) ?></span>
        </a>
      <?php endif ?>
      <?php if ($openBooking): ?>
        <button class="button secondary" type="button" hidden data-walk-in-open><?= esc(lang('Studio.walkIn')) ?></button>
      <?php endif ?>
      <?php if (\App\Services\ClinicAssistantSession::enabled()): ?>
        <a class="button secondary" href="<?= base_url('assistant') ?>"><?= esc(lang('Assistant.title')) ?></a>
      <?php endif ?>
    </div>
  </header>

  <?php if (!empty($dashboard_unavailable)): ?>
    <?php $renderUnavailable(); ?>
  <?php else: ?>
  <?php if ($showSetup): ?>
    <div class="desk-setup">
      <?php if ($v4Can('settings', 'view') && $v4Can('settings', 'edit') && !session('is_impersonating')): ?>
        <a class="button secondary" href="<?= base_url('settings?tab=hours') ?>"><?= esc(lang('Studio.pcHoursSetup')) ?></a>
      <?php endif ?>
      <?php // This partial returns after the setup section. Keep its single resume token and permission checks. ?>
      <?= view('appointment/partials/studio_booking_fields', array_merge($this->getData(), [
          'booking_context' => $deskContext, 'editing' => false, 'bookingReturn' => 'dashboard',
          'studioIcon' => $studioIcon,
      ])) ?>
    </div>
  <?php elseif ($bookingOffline): ?>
    <div class="form-notice form-notice--error" role="alert">
      <p><?= esc(lang('Studio.deskOffline')) ?></p>
      <a class="button secondary" href="<?= esc(base_url('dashboard'), 'attr') ?>"><?= esc(lang('Studio.retry')) ?></a>
    </div>
  <?php endif ?>
  <div class="dashboard-grid">
    <section class="appointment-desk" aria-labelledby="desk-title">
      <h2 id="desk-title" class="sr-only"><?= esc(lang('Studio.day')) ?></h2>

      <?php if ($studioCanVisits):
        $studioInitialRows = $studioInitialTab === 'today' ? $studioVisits : $studioUpcoming;
        $countAll = count($studioInitialRows);
        $countWaiting = 0;
        $countInChair = 0;
        $countOther = 0;
        foreach ($studioInitialRows as $r) {
            $st = (string)($r['status'] ?? 'scheduled');
            if (in_array($st, $waitingStages, true)) {
                $countWaiting++;
            } elseif ($st === 'in_chair') {
                $countInChair++;
            } else {
                $countOther++;
            }
        }
      ?>
      <div class="dashboard-toolbar">
        <div class="dashboard-tabs" role="tablist" aria-label="<?= esc(lang('Studio.day')) ?>">
          <button type="button" id="tab-today" class="dashboard-tab-btn" role="tab" data-tab="today" aria-controls="panel-today" aria-selected="<?= $studioInitialTab === 'today' ? 'true' : 'false' ?>">
            <span><?= esc(lang('Studio.deskToday')) ?></span>
            <span class="dashboard-tab-badge" id="count-tab-today"><?= count($studioVisits) ?></span>
          </button>
          <button type="button" id="tab-upcoming" class="dashboard-tab-btn" role="tab" data-tab="upcoming" aria-controls="panel-upcoming" aria-selected="<?= $studioInitialTab === 'upcoming' ? 'true' : 'false' ?>">
            <span><?= esc(lang('Studio.upcoming')) ?></span>
            <?php if (!$studioUpcomingFailed): ?>
              <span class="dashboard-tab-badge" id="count-tab-upcoming"><?= count($studioUpcoming) ?></span>
            <?php endif ?>
          </button>
        </div>

        <div class="visit-filters-bar" role="group" <?= $countAll === 0 || $studioInitialTab === 'upcoming' ? 'hidden' : '' ?> aria-label="<?= esc(lang('Studio.filtered')) ?>">
          <div class="filter-group" role="radiogroup" aria-label="<?= esc(lang('Studio.filtered')) ?>">
            <button type="button" class="filter-btn active" data-filter="all" role="radio" aria-checked="true">
              <span><?= esc(lang('Studio.deskAll')) ?></span>
              <span class="filter-count" dir="ltr">(<?= $countAll ?>)</span>
            </button>
            <button type="button" class="filter-btn" tabindex="-1" data-filter="waiting" role="radio" aria-checked="false" <?= $studioInitialTab === 'upcoming' ? 'hidden' : '' ?>>
              <span><?= esc(lang('Studio.deskWaiting')) ?></span>
              <span class="filter-count" dir="ltr">(<?= $countWaiting ?>)</span>
            </button>
            <button type="button" class="filter-btn" tabindex="-1" data-filter="in_chair" role="radio" aria-checked="false" <?= $studioInitialTab === 'upcoming' ? 'hidden' : '' ?>>
              <span><?= esc(lang('Studio.lane_care')) ?></span>
              <span class="filter-count" dir="ltr">(<?= $countInChair ?>)</span>
            </button>
            <button type="button" class="filter-btn" tabindex="-1" data-filter="other" role="radio" aria-checked="false" <?= $studioInitialTab === 'upcoming' || $countOther === 0 ? 'hidden' : '' ?>>
              <span><?= esc(lang('Finance.other')) ?></span>
              <span class="filter-count" dir="ltr">(<?= $countOther ?>)</span>
            </button>
          </div>
          <div class="stage-picker" title="<?= esc(lang('Studio.deskMoreStages'), 'attr') ?>">
          <?= $studioIcon('filter') ?>
          <span data-stage-filter hidden></span>
          <select id="visit-filter" aria-label="<?= esc(lang('Studio.deskMoreStages')) ?>">
            <?php foreach (['all' => lang('Studio.deskAll'), 'waiting' => lang('Studio.deskWaiting'), 'other' => lang('Finance.other')] + \App\Libraries\AppointmentLabels::filters($studioStageLabels) as $status => $label):
              if ($status === 'completed') continue;
              $todayOnly = !in_array($status, ['all', 'booked'], true);
            ?>
              <option value="<?= esc($status) ?>" <?= $todayOnly ? 'data-today-only' : '' ?> <?= $todayOnly && $studioInitialTab === 'upcoming' ? 'hidden disabled' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
          </select>
          </div>
        </div>
      </div>

      <?php foreach (['today' => $studioVisits, 'upcoming' => $studioUpcoming] as $tab => $rows): ?>
        <div role="tabpanel" id="panel-<?= $tab ?>" aria-labelledby="tab-<?= $tab ?>" <?= $tab !== $studioInitialTab ? 'hidden' : '' ?>>

          <?php if ($tab === 'today' && ($rows || $studioCompletedOnly)): ?>
            <a id="today-completed" class="button secondary" <?= $studioCompleted ? '' : 'hidden' ?>
               href="<?= esc(base_url('appointments?date=' . $day->format('Y-m-d') . '&status=completed'), 'attr') ?>">
              <?= esc(lang('Studio.deskViewCompleted')) ?>
              <span id="count-completed" class="dashboard-tab-badge" dir="ltr"><?= $studioCompleted ?></span>
            </a>
            <div id="today-finished" class="empty-agenda" <?= $studioCompletedOnly ? '' : 'hidden' ?>>
              <div class="empty-calendar-icon"><?= $studioIcon('calendar') ?></div>
              <h3><?= esc(lang('Studio.todayFinished')) ?></h3>
            </div>
          <?php endif ?>
          <?php if ($tab === 'upcoming' && $studioUpcomingFailed): ?>
            <?php $renderUnavailable(); ?>
          <?php elseif (!$rows && ($tab === 'upcoming' || !$studioCompletedOnly)): ?>
            <div class="empty-agenda">
              <div class="empty-calendar-icon"><?= $studioIcon('calendar') ?></div>
              <?php if ($tab === 'today'): ?>
                <h3><?= esc(lang('Studio.todayNoBookings')) ?></h3>
              <?php else: ?>
                <h3><?= esc(lang('Studio.noUpcoming')) ?></h3>
                <p><?= esc(lang('Studio.noUpcomingHelp')) ?></p>
              <?php endif; ?>
            </div>
          <?php elseif ($rows): ?>
            <?php if ($tab === 'today'): ?>
              <div id="visit-handoff" class="form-notice" role="status" aria-atomic="true" hidden></div>
            <?php endif; ?>
            <div class="visit-deck visit-table-scroll grid-scroll" tabindex="0" role="region" aria-labelledby="tab-<?= $tab ?>">
              <div class="visit-header-row" aria-hidden="true">
                <div class="col-head col-head-time"><?= esc(lang('Studio.time')) ?></div>
                <div class="col-head col-head-identity"><?= esc(lang('Studio.name')) ?></div>
                <div class="col-head col-head-resource"><?= esc(lang('DoctorScheduling.doctorRequired')) ?></div>
                <div class="col-head col-head-status"><?= esc(lang('Studio.status')) ?></div>
                <div class="col-head col-head-action visit-action-head"><?= esc(lang('Studio.actions')) ?></div>
              </div>
              <div class="visit-list" role="list">
                <?php
                // Compare displayed names across the whole tab, before any stage filter.
                // Only the comparison key is folded. Visit and file IDs still own every action.
                $visitNames = $nameKeys = [];
                foreach ($rows as $i => $visit) {
                    $name = trim(($visit['first_name'] ?? '').' '.($visit['last_name'] ?? ''));
                    $folded = Normalizer::normalize($name, Normalizer::FORM_KC_CF);
                    $key = trim(preg_replace('/\s+/u', ' ', $folded !== false ? $folded : $name) ?? '');
                    if ($key === '') {
                        $name = lang('UI.patientUnknown');
                        $key = Normalizer::normalize($name, Normalizer::FORM_KC_CF);
                    }
                    $visitNames[$i] = $name;
                    $nameKeys[$i] = $key;
                }
                $nameCounts = array_count_values($nameKeys);
                foreach ($rows as $i => $visit):
                  $visitId = (int)$visit['id'];
                  $patientId = (int)($visit['patient_id'] ?? 0);
                  $name = $visitNames[$i];
                  $sharedName = $nameCounts[$nameKeys[$i]] > 1;
                  $stage = (string)($visit['status'] ?? '');
                  $target = $tab === 'today' && $studioCanEditVisits
                      ? \App\Services\TodayRoutingService::primaryNextStage($stage) : null;
                  $nextAction = $nextActions[$target] ?? null;
                  $stageRevision = $nextAction ? \App\Services\AppointmentStageReview::revision($visit) : null;
                  $type = (string)($visit['appointment_type'] ?? '');
                  $typeLabel = $visitTypes[$type] ??= lang('Studio.type_' . $type);
                  if ($typeLabel === 'Studio.type_' . $type) $typeLabel = $type;
                  $doctor = trim((string)($visit['chair_name'] ?? ''));
                  $doctorId = (int) ($visit['provider_user_id'] ?? 0);
                  $doctorLabel = $doctorId > 0
                      ? \App\Libraries\ProviderDisplayLabel::forOption($doctorId, $doctor)
                      : \App\Libraries\ProviderDisplayLabel::forUnassignedOption($doctor);
                  $room = trim((string)($visit['room_name_snapshot'] ?? ''));
                  $roomLabel = \App\Libraries\AppointmentRoomLabel::forAppointment($visit);
                  $canOpenFile = $studioCanViewPatients && $patientId > 0;
                  $identityRef = 'file-' . $tab . '-' . $visitId;
                  $late = $tab !== 'upcoming' && !empty($visit['is_late']) && (int) ($visit['late_minutes'] ?? 0) > 0;
                  $identityCode = $canOpenFile ? trim((string) ($visit['patient_number'] ?? $visit['patient_code'] ?? '')) : '';
                  if ($identityCode === '') $identityCode = '#' . ($canOpenFile ? $patientId : $visitId);
                  $visitHref = workflow_context_url('appointment/' . $visitId, 'dashboard');
                  $encounter = $visit['encounter_action'] ?? null;
                  $encounterType = $encounter['type'] ?? 'fallback';
                  $hasEncounterAction = $encounterType !== 'fallback' && !empty($encounter['url']);
                  $encounterUrl = $hasEncounterAction ? ($encounter['url'] ?? '') : '';
                  $encounterLabelKey = $hasEncounterAction ? ($encounter['label_key'] ?? '') : '';
                  $encounterLabel = $hasEncounterAction ? lang('UI.'.$encounterLabelKey) : '';
                  $encounterAccessibleLabel = $hasEncounterAction ? ($encounterLabel.($name !== '' ? ' - '.$name : '')) : '';
                ?>
                <article class="visit-entry" role="listitem"
                  data-stage="<?= esc($stage, 'attr') ?>"
                  <?php if ($stageRevision !== null): ?>
                  data-record-revision="<?= esc($stageRevision, 'attr') ?>"
                  <?php endif ?>
                  data-doctor="<?= esc($doctorLabel ?: lang('Studio.notAssigned'), 'attr') ?>"
                  data-room="<?= esc($roomLabel ?: lang('Studio.notAssigned'), 'attr') ?>"
                  <?php if ($studioCanEditVisits): ?>
                  data-edit-href="<?= esc(workflow_context_url('appointment/' . $visitId . '/edit', 'dashboard'), 'attr') ?>"
                  <?php endif ?>
                  data-visit-id="<?= $visitId ?>"
                  data-patient-name="<?= esc($name, 'attr') ?>"
                  data-encounter-type="<?= esc($encounterType, 'attr') ?>"
                  data-encounter-url="<?= esc($encounterUrl, 'attr') ?>"
                  data-encounter-label="<?= esc($encounterLabel, 'attr') ?>"
                  data-encounter-aria-label="<?= esc($encounterAccessibleLabel, 'attr') ?>">
                  <div class="visit-card-meta">
                    <div class="visit-col visit-col-time">
                      <a class="visit-link" aria-describedby="<?= $identityRef ?><?= $late ? ' late-'.$identityRef : '' ?>" href="<?= esc($visitHref, 'attr') ?>" aria-label="<?= esc(lang('Studio.details').' - '.$name, 'attr') ?>">
                        <span class="visit-time-combined visit-card-time" dir="ltr">
                          <strong class="visit-time-val"><?= esc(formatTime($visit['appointment_time'] ?? '')) ?></strong>
                          <span class="visit-duration-val">(<?= isset($visit['duration']) ? esc((string)(int)$visit['duration'].' '.lang('Studio.minutes')) : '-' ?>)</span>
                        </span>
                        <?php if ($tab === 'upcoming'): ?>
                          <small class="visit-date-val"><?= esc(formatDate($visit['appointment_date'] ?? date('Y-m-d'))) ?></small>
                        <?php elseif ($late): ?>
                          <small class="visit-late" id="late-<?= $identityRef ?>"><?= esc(lang('Studio.visitLate', [(int)$visit['late_minutes']])) ?></small>
                        <?php endif; ?>
                      </a>
                    </div>

                    <div class="visit-col visit-col-identity visit-card-identity">
                      <a class="visit-person" href="<?= esc($canOpenFile ? workflow_context_url('patient/'.$patientId, 'dashboard') : $visitHref, 'attr') ?>"
                         <?= $canOpenFile ? 'data-file' : '' ?>>
                        <strong class="patient-name"><bdi><?= esc($name) ?></bdi></strong>
                        <?php if ($typeLabel !== ''): ?><small class="visit-type"><?= esc($typeLabel) ?></small><?php endif ?>
                        <small class="patient-code" id="<?= $identityRef ?>" dir="ltr"<?= $sharedName ? ' data-shared-name' : '' ?>><?= esc($identityCode) ?></small>
                        <?php if (!empty($visit['phone'])): ?><small class="patient-phone" dir="ltr"><?= esc($visit['phone']) ?></small><?php endif ?>
                      </a>
                    </div>
                    <div class="visit-col visit-col-resource">
                      <bdi class="resource-name"><?= esc($doctorId > 0 ? ($doctor ?: $doctorLabel) : lang('DoctorScheduling.unassignedDoctor')) ?></bdi>
                      <?php if ($roomLabel): ?><small class="resource-room"><bdi><?= esc($room ?: $roomLabel) ?></bdi></small><?php endif ?>
                      <small class="resource-reference"><bdi><?= esc($doctorLabel) ?></bdi> · <bdi><?= esc($roomLabel) ?></bdi></small>
                    </div>
                    <div class="visit-col visit-col-status visit-card-status-wrap">
                      <span class="status-badge status-<?= esc($stage, 'attr') ?>">
                        <span></span>
                        <span class="status-badge-text"><?= esc($studioStageLabels[$stage] ?? $stage) ?></span>
                      </span>
                    </div>
                  </div>

                  <div class="visit-action-slot">
                    <div class="visit-col visit-col-action visit-action">
                      <div class="visit-action-group">
                        <?php $showEncounter = $tab === 'today' && $stage === 'in_chair' && $hasEncounterAction; ?>
                        <?php if ($showEncounter): ?>
                          <a class="button secondary encounter-btn" aria-describedby="<?= $identityRef ?>" href="<?= esc($encounterUrl, 'attr') ?>" aria-label="<?= esc($encounterAccessibleLabel, 'attr') ?>"><?= esc($encounterLabel) ?></a>
                        <?php endif ?>
                        <?php if ($target === 'in_chair' && \App\Services\AppointmentEffectiveSchedule::needsChair($visit)): ?>
                          <a class="button primary" data-assign-chair href="<?= esc($visitHref . '#assign-chair', 'attr') ?>" aria-describedby="<?= $identityRef ?>"><?= esc(lang('Studio.chooseChair')) ?></a>
                        <?php elseif ($nextAction): ?>
                          <form method="post" action="<?= base_url('appointment/'.$visitId.'/transition') ?>" class="inline-transition-form" data-appointment-transition>
                            <?= csrf_field() ?>
                            <input type="hidden" name="status" value="<?= esc($target, 'attr') ?>">
                            <?php if ($target === 'checkout'): ?><input type="hidden" name="finish_if_clear" value="1"><?php endif ?>
                            <input type="hidden" name="expected_status" value="<?= esc($stage, 'attr') ?>">
                            <input type="hidden" name="record_revision" value="<?= esc($stageRevision, 'attr') ?>">
                            <input type="hidden" name="return_to" value="dashboard">
                            <button type="submit" class="button primary transition-btn" aria-describedby="<?= $identityRef ?>" aria-label="<?= esc($nextAction.($name !== '' ? ' - '.$name : ''), 'attr') ?>"><?= esc($nextAction) ?></button>
                          </form>
                        <?php endif ?>
                        <?php if (!$showEncounter && (!$nextAction || $stage === 'in_chair')): ?>
                          <a class="button secondary" href="<?= esc($visitHref, 'attr') ?>" aria-describedby="<?= $identityRef ?>" aria-label="<?= esc($studioActionView.($name !== '' ? ' - '.$name : ''), 'attr') ?>"><?= esc($studioActionView) ?></a>
                        <?php endif ?>
                      </div>
                    </div>
                  </div>
                </article>
                <?php endforeach; ?>
              </div>
            </div>
            <p class="filter-empty" hidden><?= esc(lang('Studio.emptyList')) ?></p>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <div class="desk-footer">
          <a class="text-link" href="<?= base_url('appointments') ?>"><?= esc(lang('Studio.allVisits')) ?></a>
          <?php if ($v4Can('appointments', 'calendar')): ?>
            <a class="text-link" href="<?= base_url('appointment/calendar') ?>">
              <?= $studioIcon('calendar') ?>
              <span><?= esc(lang('Studio.calendar')) ?></span>
            </a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="desk-tasks">
          <h2><?= esc(lang('Studio.quick')) ?></h2>
          <?php foreach ([
              ['finance', 'view', 'finance', 'Studio.deskMoney', 'wallet'],
              ['finance', 'reports', 'finance/reports', 'Studio.financialAnalysis', 'report'],
              ['patients', 'view', 'patients', 'Studio.registry', 'people'],
              ['examinations', 'view', 'examinations', 'UI.menuExaminations', 'chart'],
              ['inventory', 'view', 'inventory', 'UI.menuInventory', 'box'],
              ['settings', 'view', 'settings', 'UI.menuSettings', 'settings'],
          ] as [$module, $action, $path, $label, $icon]):
              if ($path === 'finance/reports' ? empty($can_access_finance_reports) : !$v4Can($module, $action)) continue; ?>
            <a class="button secondary" href="<?= esc(base_url($path), 'attr') ?>"><?= $studioIcon($icon) ?><?= esc(lang($label)) ?></a>
          <?php endforeach ?>
          <a class="button secondary" href="<?= base_url('profile') ?>"><?= $studioIcon('user') ?><?= esc(lang('Studio.profile')) ?></a>
        </div>
      <?php endif; ?>
    </section>

    <aside class="dashboard-rail-panel" aria-label="<?= esc(lang('Studio.deskFollow'), 'attr') ?>">
      <?php if ($studioCanVisits && ($studioVisits || $studioUpcoming)): ?>
        <div data-visit-dock>
          <section class="visit-focus" data-visit-pane aria-labelledby="active-visit-name" hidden>
            <div class="visit-focus-identity">
              <header>
                <div><?= $studioIcon('clock') ?><bdi data-time dir="ltr"></bdi><span data-type></span></div>
                <span class="status-badge" data-status></span>
                <button type="button" class="icon-button" data-dismiss-visit aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
              </header>
              <h2 id="active-visit-name" dir="auto" tabindex="-1"></h2>
              <div class="visit-contact"><bdi dir="ltr" data-phone></bdi><bdi dir="ltr" data-code></bdi></div>
              <p class="visit-focus-date"><bdi data-date></bdi><bdi data-duration></bdi></p>
            </div>
            <dl>
              <div><dt><?= esc(lang('Studio.deskVisitDoctor')) ?></dt><dd><bdi data-doctor></bdi></dd></div>
              <div><dt><?= esc(lang('Studio.deskVisitRoom')) ?></dt><dd><bdi data-room></bdi></dd></div>
            </dl>
            <div data-visit-tools></div>
            <div class="visit-focus-links">
              <?php if ($studioCanViewPatients): ?><a data-file-link hidden><?= $studioIcon('user') ?><?= esc(lang('Studio.deskFile')) ?></a><?php endif ?>
              <a data-encounter-link hidden><?= $studioIcon('chart') ?><span></span></a>
              <?php if ($studioCanEditVisits): ?><a data-edit-link hidden><?= $studioIcon('calendar') ?><?= esc(lang('Studio.deskEdit')) ?></a><?php endif ?>
              <a data-details-link hidden><?= $studioIcon('eye') ?><?= esc(lang('Studio.visitDetails')) ?></a>
            </div>
          </section>
        </div>
        <dialog id="visit-sheet" aria-labelledby="active-visit-name" closedby="any"></dialog>
      <?php endif ?>
      <?php
      $queues = array_filter([
          ['examinations', 'examination?documentation=ready_to_sign', 'notes', 'chart', $studioDocs['ready_to_sign_count'] ?? null],
          ['appointments', 'appointments?view=all&status=recent_missed', 'recover', 'calendar', $studioRecovery['count'] ?? null],
          ['treatments', 'treatments?accepted_page=1#accepted-treatments', 'accepted', 'tooth', $studioAccepted['count'] ?? null],
      ], static fn($queue) => $v4Can($queue[0], 'view'));
      // Keep the configured order within each group. Missing counts need attention before known zeros.
      $priority = static fn($queue) => $queue[4] === null ? 1 : ((int)$queue[4] > 0 ? 0 : 2);
      usort($queues, static fn($a, $b) => $priority($a) <=> $priority($b));
      if ($queues): ?>
        <div class="attention-rail">
          <h2 id="attention-title"><?= esc(lang('Studio.deskFollow')) ?></h2>
          <?php foreach ($queues as [, $url, $label, $icon, $count]): ?>
            <a class="attention-queue-link attention-queue-link--<?= $label ?>" <?= $count === null ? 'data-unavailable' : ((int)$count === 0 ? 'data-quiet' : '') ?> href="<?= esc(base_url($url), 'attr') ?>">
              <?= $studioIcon($icon) ?>
              <span><?= esc(lang($label === 'notes' ? 'Studio.deskSign' : 'Studio.'.$label.'Task')) ?></span>
              <span class="attention-queue-count" dir="ltr"><?= $count === null ? '—' : (int) $count ?></span>
            </a>
          <?php endforeach; ?>
          <?php if (in_array(null, array_column($queues, 4), true)) $renderUnavailable(); ?>
        </div>
      <?php endif ?>

      <?php if ($studioCanViewPatients): ?>
        <section class="recent-patients-card" aria-labelledby="recent-title">
          <div class="recent-patients-header">
            <h3 id="recent-title" class="recent-patients-title"><?= esc(lang('Studio.recent')) ?></h3>
            <a class="recent-patients-link" href="<?= base_url('patients') ?>"><?= esc(lang('Studio.registry')) ?></a>
          </div>
          <div class="recent-patients-list">
            <?php foreach (array_slice($recent_patients ?? [], 0, 4) as $i => $person):
              $name = trim(($person['first_name'] ?? '').' '.($person['last_name'] ?? ''));
            ?>
              <a class="recent-patient-item" href="<?= esc(workflow_context_url('patient/'.(int)$person['id'], 'dashboard')) ?>">
                <span class="patient-avatar avatar-tone-<?= $i % 4 ?>"><?= esc($studioInitials($name)) ?></span>
                <span class="patient-info">
                  <strong class="patient-name"><?= esc($name) ?></strong>
                  <small class="patient-code" dir="ltr"><?= esc($person['patient_id'] ?? '') ?></small>
                </span>
              </a>
            <?php endforeach; ?>
            <?php if (!isset($recent_patients)): ?>
              <?php $renderUnavailable(); ?>
            <?php elseif (!$recent_patients): ?>
              <p class="filter-empty"><?= esc(lang('Studio.noPatients')) ?></p>
            <?php endif; ?>
          </div>
        </section>
      <?php endif; ?>
    </aside>
  </div>
  <?php endif ?>
</div>

<?php if ($v4Can('patients', 'create')): ?>
  <?= view('patient/partials/studio_intake_dialog', ['studioIcon' => $studioIcon, 'intakeReturn' => 'dashboard', 'studioCanCreatePatient' => true]) ?>
<?php endif ?>
<?php if ($openBooking): ?>
  <?= view('appointment/partials/studio_create_dialog', array_merge($this->getData(), ['booking_context' => $deskContext, 'studioIcon' => $studioIcon, 'bookingReturnTo' => 'dashboard', 'studioCanCreateAppointment' => true, 'hasPatientIntake' => $v4Can('patients', 'create')])) ?>
<?php endif ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<div id="today-transitions-config" hidden
  data-review="<?= esc(lang('Studio.deskSelect'), 'attr') ?>"
  data-visit-started="<?= esc(lang('Studio.visitStarted'), 'attr') ?>"
  data-visit-details="<?= esc(lang('Studio.visitDetails'), 'attr') ?>"
  data-action-arrival="<?= esc($studioActionArrival, 'attr') ?>"
  data-action-start-visit="<?= esc($studioActionStartVisit, 'attr') ?>"
  data-finish-care="<?= esc($finishCare, 'attr') ?>"
  data-action-view="<?= esc($studioActionView, 'attr') ?>"
  data-status-updating="<?= esc(lang('UI.appointmentUpdating'), 'attr') ?>"
  data-status-stale="<?= esc(lang('UI.appointmentStatusStale'), 'attr') ?>"
  data-review-changed="<?= esc(lang('Studio.recordNeedsReview'), 'attr') ?>"
  data-status-error="<?= esc(lang('UI.appointmentTransitionError'), 'attr') ?>"
  data-status-uncertain="<?= esc(lang('UI.appointmentUncertainOutcome'), 'attr') ?>"
  data-base-url="<?= esc(base_url('appointment/'), 'attr') ?>"
  data-can-edit="<?= $studioCanEditVisits ? '1' : '0' ?>"
  <?php foreach ($studioStageLabels as $s => $lbl): ?>
  data-label-<?= esc($s, 'attr') ?>="<?= esc($lbl, 'attr') ?>"
  <?php endforeach; ?>
></div>
<script src="<?= base_url('assets/js/studio-today-transitions.js') ?>?v=<?= esc(asset_version('assets/js/studio-today-transitions.js')) ?>" defer></script>
<?= $this->endSection() ?>
