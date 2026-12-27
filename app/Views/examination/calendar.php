<?php
helper('asset');
include APPPATH.'Views/layouts/partials/studio_icons.php';
$tr = static fn($key) => esc(lang('Examination.'.$key));
$labels = [
    'close' => lang('Examination.close'), 'more' => lang('Studio.examMoreRecords'),
    'count' => lang('Studio.examCalendarLoaded'),
    'prev' => lang('Studio.previous'), 'next' => lang('Studio.next'), 'today' => lang('Studio.today'),
    'month' => lang('Studio.examCalendarMonth'), 'week' => lang('Studio.examCalendarWeek'),
    'agenda' => lang('Studio.examCalendarList'), 'empty' => lang('Studio.examCalendarEmpty'),
    'allDay' => lang('Studio.examCalendarAllDay'), 'date' => lang('Examination.examination_date'),
    'patient' => lang('Examination.detail_patient'), 'patientCode' => lang('Examination.patient_number'),
    'reference' => lang('Examination.examination_id_label'), 'type' => lang('Examination.detail_examination_type'),
    'status' => lang('Examination.detail_status'), 'lock' => lang('Examination.clinical_note_governance'),
    'signed' => lang('Examination.note_signed_locked'), 'unsigned' => lang('Examination.note_unsigned'),
    'unknown' => lang('Examination.unknown'),
];
$labels['statuses']['entered_in_error'] = lang('ClinicalReview.errorStatus');
$statuses = ['completed','in_progress','pending','cancelled','scheduled'];
foreach ($statuses as $value) $labels['statuses'][$value] = lang('Examination.status_'.$value);
foreach (['initial','periodic','emergency','follow_up'] as $value) $labels['types'][$value] = lang('Examination.type_'.$value);
$config = [
    'url' => base_url('examination/calendar-events'),
    'recordBase' => base_url('examination/'),
    'locale' => service('request')->getLocale(),
    'today' => $clinic_today,
    'labels' => $labels,
];
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['studio-calendar','studio-exam-calendar'] as $name): $asset = 'assets/css/'.$name.'.css'; ?>
    <link rel="stylesheet" href="<?= base_url($asset) ?>?v=<?= esc(asset_version($asset)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="exam-calendar-page">
    <header class="exam-calendar-heading">
        <div>
            <h1><?= $tr('calendar_title') ?></h1>
            <p id="exam-calendar-scope"><?= esc(lang('Studio.examCalendarScope')) ?></p>
        </div>
        <nav>
            <a class="button secondary" href="<?= base_url('examination') ?>"><?= $tr('back_to_examinations') ?></a>
            <?php if (has_permission('examinations','create')): ?>
                <a class="button primary" id="exam-calendar-create" href="<?= base_url('examination/create') ?>"><?= $tr('new_examination') ?></a>
            <?php endif ?>
        </nav>
    </header>
    <section class="calendar-workspace" aria-label="<?= $tr('calendar_title') ?>" aria-describedby="exam-calendar-scope">
        <p id="loading-indicator" role="status" hidden><?= $tr('loading_calendar_events') ?></p>
        <div id="exam-calendar-error" role="alert" hidden
             data-session="<?= esc(lang('Studio.commandSession'), 'attr') ?>"
             data-disabled="<?= esc(lang('Studio.commandAccountDisabled'), 'attr') ?>"
             data-context="<?= esc(lang('Studio.contextChanged'), 'attr') ?>"
             data-forbidden="<?= esc(lang('Studio.commandForbidden'), 'attr') ?>">
            <p><?= esc(lang('Studio.examCalendarFailed')) ?></p>
            <button class="button secondary" type="button" id="exam-calendar-retry"><?= esc(lang('Studio.retry')) ?></button>
        </div>
        <p id="exam-calendar-count" role="status" tabindex="-1"></p>
        <div id="calendar"></div>
    </section>

    <dialog id="examinationModal" class="exam-calendar-drawer" aria-labelledby="exam-calendar-title" aria-describedby="examinationDetails">
        <header>
            <h2 id="exam-calendar-title"><?= $tr('examination_details') ?></h2>
            <button type="button" class="icon-button" data-close aria-label="<?= $tr('close') ?>"><?= $studioIcon('close') ?></button>
        </header>
        <dl id="examinationDetails"></dl>
        <footer>
            <a class="button primary" id="openExaminationBtn"><?= $tr('documentation_open_record') ?></a>
            <?php if (has_permission('examinations','edit')): ?>
                <a class="button secondary" id="editExaminationBtn" hidden><?= $tr('edit_examination') ?></a>
            <?php endif ?>
            <button type="button" class="button secondary" data-close><?= $tr('close') ?></button>
        </footer>
    </dialog>
    <script type="application/json" id="exam-calendar-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js"></script>
<script src="<?= base_url('assets/js/studio-exam-calendar.js') ?>?v=<?= esc(asset_version('assets/js/studio-exam-calendar.js')) ?>" defer></script>
<?= $this->endSection() ?>
