<?php
$url = static fn(string $tab, int $page = 1) => site_url('users/'.(int) $viewedUser->id.'?tab='.$tab.'&page='.$page.(!empty($return_to) ? '&return_to='.rawurlencode($return_to) : ''));
$tab = $workspace['tab'];
$page = $workspace['page'];
?>
<nav class="doctor-tabs" data-doctor-context="<?= (int) session('active_clinic_id') ?>-<?= (int) $viewedUser->id ?>-<?= (int) ($current_user->id ?? 0) ?>" aria-label="<?= esc($name, 'attr') ?>">
    <?php foreach ($workspace['tabs'] as $key): ?>
        <a data-section="<?= esc($key, 'attr') ?>" class="button <?= $tab === $key ? 'primary' : 'secondary' ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?> href="<?= esc($url($key, $tab === $key ? $page : 1), 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.tabs.'.$key)) ?></a>
    <?php endforeach ?>
</nav>
<div role="status" data-doctor-status data-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>" data-error="<?= esc(lang('Studio.requestFailed'), 'attr') ?>" hidden></div>
<button type="button" class="button secondary" data-doctor-retry hidden><?= esc(lang('Studio.retry')) ?></button>
<div data-doctor-panel="<?= esc($tab, 'attr') ?>" data-page="<?= (int) $page ?>">
<?php if (!in_array($tab, ['profile', 'finance'], true)): ?>
<section class="form-section">
    <?php foreach ($workspace['rows'] as $record): ?>
        <a class="doctor-record" href="<?= esc(workflow_context_url(rtrim($tab, 's').'/'.(int) $record['id'], 'users/'.(int) $viewedUser->id.'?tab='.$tab.'&page='.$page), 'attr') ?>">
            <strong><?= esc(isset($record['patient_number']) ? trim($record['first_name'].' '.$record['last_name']).' · '.$record['patient_number'] : '#'.$record['id']) ?></strong>
            <span><?= esc($record['room_name_snapshot'] ?? \App\Libraries\TreatmentCatalog::recordName($record)) ?></span>
            <?php if (!empty($record['record_date'])): ?>
                <span dir="ltr"><?= esc(formatDate($record['record_date'])) ?> <?= isset($record['appointment_time']) ? esc(formatTime($record['appointment_time'])) : '' ?></span>
            <?php endif ?>
        </a>
    <?php endforeach ?>
    <?php if (!$workspace['rows']): ?><p><?= esc(lang('DoctorScheduleSettings.noRecords')) ?></p><?php endif ?>
    <?php if ($page > 1): ?><a data-doctor-page class="button secondary" href="<?= esc($url($tab, $page-1), 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.previous')) ?></a><?php endif ?>
    <?php if ($workspace['more']): ?><a data-doctor-page class="button secondary" href="<?= esc($url($tab, $page+1), 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.next')) ?></a><?php endif ?>
</section>
<?php endif ?>
