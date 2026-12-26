<?php
helper('asset');
include APPPATH.'Views/layouts/partials/view_permissions.php';
include APPPATH.'Views/layouts/partials/studio_icons.php';

$all = ($view_mode ?? '') === 'all';
$page = (int) ($pagination['current_page'] ?? 1);
$filters = [
    'view' => $all ? 'all' : '',
    'date' => $selected_date ?? $clinic_today ?? date('Y-m-d'),
    'search_ref' => $search_ref ?? null,
    'status' => $selected_status ?? '',
];
$filtered = !empty($filters['search_ref']) || $filters['status'] !== '';
$recent = $all && $filters['status'] === 'recent_missed';
$listPath = static fn(array $changes) => 'appointments?' . http_build_query(array_merge($filters, $changes), '', '&', PHP_QUERY_RFC3986);
$filterUrl = static fn(array $changes) => base_url($listPath($changes));
$listReturn = $listPath($all ? ['page' => $page] : []);
$canBook = $v4Can('appointments', 'create');
$calendarPath = 'appointment/calendar?' . http_build_query(array_filter([
    'date' => $filters['date'], 'search_ref' => $filters['search_ref'], 'status' => $recent ? '' : $filters['status'],
], static fn($value) => $value !== '' && $value !== null), '', '&', PHP_QUERY_RFC3986);
$bookingPath = $all ? 'appointment/create' : 'appointment/create?date='.rawurlencode($filters['date']);
$stageLabels = \App\Libraries\AppointmentLabels::deskStages();
if ($all) {
    $stageLabels['recent_missed'] = lang($recent ? 'Studio.recoverTask' : 'Studio.recentMissed');
}

// The recovery window spans dates. Only that status needs clearing on the way back.
$regularStatus = $filters['status'] === 'recent_missed' ? '' : $filters['status'];
// The recovery scope stays visible in the navigation even when its search is closed.
$showFilters = $filtered && (!$recent || !empty($filters['search_ref']) || empty($appointments));
$views = [
    [!$all, 'clock', lang('UI.appointmentDailyView'), ['view'=>'', 'status'=>$regularStatus]],
    [$all && !$recent, 'chart', lang('Studio.allVisits'), ['view'=>'all', 'status'=>$regularStatus]],
    [$recent, 'calendar', lang($recent ? 'Studio.recentMissed' : 'Studio.recoverTask'), ['view'=>'all', 'status'=>'recent_missed']],
];
$total = $all ? (int) ($pagination['total_count'] ?? 0) : count($appointments ?? []);
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['studio-create-dialog','studio-forms','studio-directory','studio-records','studio-care'] as $stylesheet): ?>
    <?php $asset = 'assets/css/'.$stylesheet.'.css'; ?>
    <link rel="stylesheet" href="<?= base_url($asset) ?>?v=<?= esc(asset_version($asset)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="visit-desk">
    <div class="visit-heading">
        <h1><?= esc(lang('Studio.day')) ?></h1>
        <?php if ($canBook): ?>
            <button class="button secondary" type="button" hidden data-walk-in-open><?= esc(lang('Studio.walkIn')) ?></button>
            <a class="button primary" data-booking-create-open href="<?= esc(workflow_context_url($bookingPath, $listReturn), 'attr') ?>">
                <?= $studioIcon('plus') ?><?= esc(lang('Studio.book')) ?>
            </a>
        <?php endif ?>
        <?php if ($v4Can('appointments', 'calendar')): ?>
            <a class="button secondary" href="<?= esc(base_url($calendarPath), 'attr') ?>">
                <?= $studioIcon('calendar') ?><?= esc(lang('Studio.calendar')) ?>
            </a>
        <?php endif ?>
    </div>
    <div class="visit-toolbar">
        <nav class="visit-views" aria-label="<?= esc(lang('UI.menuAppointments'), 'attr') ?>">
            <?php foreach ($views as [$current, $icon, $label, $changes]): ?>
                <?php if ($current): ?>
                    <span class="visit-current" aria-current="page">
                        <?= $studioIcon('check') ?>
                        <?php if ($all): ?>
                            <span class="visit-scope"><?= esc($label) ?></span>
                        <?php else: ?>
                            <?php if ($filters['date'] === ($clinic_today ?? null)): ?><?= esc(lang('Studio.today')) ?><?php endif ?>
                            <time datetime="<?= esc($filters['date'], 'attr') ?>"><?= esc($selected_date_formatted ?? formatDate($filters['date'])) ?></time>
                        <?php endif ?>
                        <span class="visit-total"><?= $total ?></span>
                    </span>
                <?php else: ?>
                    <a class="button secondary" href="<?= esc($filterUrl($changes + ['page'=>1]), 'attr') ?>">
                        <?= $studioIcon($icon) ?><?= esc($label) ?>
                    </a>
                <?php endif ?>
            <?php endforeach ?>
            <?php if (!$all && !empty($clinic_today) && $filters['date'] !== $clinic_today): ?>
                <a class="button secondary" href="<?= esc($filterUrl(['date'=>$clinic_today]), 'attr') ?>">
                    <?= $studioIcon('clock') ?><?= esc(lang('Studio.today')) ?>
                </a>
            <?php endif ?>
        </nav>
        <?php if (!$showFilters): ?>
            <button type="button" class="button secondary visit-options" aria-controls="visit-filter-row" aria-expanded="true" hidden>
                <?= $studioIcon('filter') ?>
                <?= !$all ? esc(lang('Studio.chooseDate')).' · ' : '' ?><?= esc(lang('UI.appointmentSearch')) ?> · <?= esc(lang('UI.appointmentFilterAction')) ?>
            </button>
        <?php endif ?>
        <div class="visit-filter-row" id="visit-filter-row">
            <form method="post" action="<?= base_url('appointments/filter') ?>" class="visit-filters">
                <?= csrf_field() ?>
                <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
                <input type="hidden" name="view" value="<?= $filters['view'] ?>">
                <?php if ($all): ?>
                    <input type="hidden" name="date" value="<?= esc($filters['date'], 'attr') ?>">
                <?php else: ?>
                    <div class="form-field visit-date">
                        <label for="visit-date"><?= esc(lang('Studio.chooseDate')) ?></label>
                        <input type="date" id="visit-date" name="date" required value="<?= esc($filters['date'], 'attr') ?>">
                    </div>
                <?php endif ?>
                <div class="form-field visit-search">
                    <label for="visit-search"><?= esc(lang('Studio.searchDirectory')) ?></label>
                    <input type="search" name="search" id="visit-search" dir="auto" maxlength="200" autocomplete="off" placeholder="<?= esc(lang('Studio.patientSearchHint'), 'attr') ?>" value="<?= esc($search_term ?? '', 'attr') ?>">
                </div>
                <div class="form-field visit-status">
                    <label for="visit-status"><?= esc(lang('Studio.status')) ?></label>
                    <select id="visit-status" name="status">
                        <option value=""><?= esc(lang('Studio.all')) ?></option>
                        <?php foreach (\App\Libraries\AppointmentLabels::filters($stageLabels, $filters['status']) as $value => $label): ?>
                            <option value="<?= esc($value, 'attr') ?>" <?= $filters['status'] === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
                <button class="button secondary" type="submit"><?= $studioIcon('search') ?><?= esc(lang('Studio.filter')) ?></button>
            </form>
            <?php if ($filtered): ?>
                <a class="button secondary" href="<?= esc($filterUrl(['search_ref'=>null,'status'=>'']), 'attr') ?>"><?= $studioIcon('close') ?><?= esc(lang('Studio.reset')) ?></a>
            <?php endif ?>
        </div>
    </div>
</header>
<?php if (!empty($search_expired)): ?><p class="form-notice" role="status"><?= esc(lang('Studio.visitSearchExpired')) ?></p><?php endif ?>
<?php if (session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif ?>
<?php if (!$all): ?>
    <?= view('appointment/partials/visit_day', [
        'appointments' => $appointments ?? [], 'stageLabels' => $stageLabels, 'listReturn' => $listReturn,
    ]) ?>
<?php else: ?>
    <?= view('appointment/partials/visit_list', [
        'appointments' => $appointments ?? [], 'stageLabels' => $stageLabels, 'listReturn' => $listReturn,
        'page' => $page, 'hasMore' => !empty($pagination['has_more']), 'filterUrl' => $filterUrl,
        'recent' => $recent, 'v4Can' => $v4Can, 'canBook' => $canBook, 'studioIcon' => $studioIcon,
    ]) ?>
<?php endif ?>
<?= view('appointment/partials/studio_create_dialog', array_merge($this->getData(), ['studioIcon'=>$studioIcon, 'bookingReturnTo'=>$listReturn])) ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if (!$showFilters): ?>
    <script src="<?= base_url('assets/js/studio-appointment-filters.js') ?>?v=<?= esc(asset_version('assets/js/studio-appointment-filters.js')) ?>" defer></script>
<?php endif ?>
<?php if ($all): ?>
    <script id="records-config" type="application/json">{}</script>
    <script src="<?= base_url('assets/js/studio-records.js') ?>?v=<?= esc(asset_version('assets/js/studio-records.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
