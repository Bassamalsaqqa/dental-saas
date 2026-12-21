<?php
use App\Libraries\ActivityPresentation;

$platform = ($activity_plane ?? 'tenant') === 'platform';
$prefix = $platform ? 'controlplane/activity-log' : 'activity-log';
$title = lang($platform ? 'UI.cpSystemActivity' : 'ActivityLog.title');
$options = $platform ? [
    'event_type' => ['eventTypeFilter', 'event', 'allEvents', $filters['event_types'] ?? [], 'platform'],
] : [
    'entity_type' => ['entityTypeFilter', 'entityType', 'allTypes', $filters['entity_types'] ?? [], 'entity'],
    'action' => ['actionFilter', 'action', 'allActions', $filters['actions'] ?? [], 'action'],
];
$links = !$platform && isset($v4Can) ? ActivityPresentation::links($v4Can) : [];
$words = [];
foreach (['event', 'activity', 'user', 'entity', 'description', 'time', 'ipAddress', 'action', 'route',
    'reference', 'details', 'openActivityDetails', 'record', 'notAvailable', 'failedToLoadActivities',
    'previousResults'] as $key) {
    $words[$key] = lang('ActivityLog.' . $key);
}
$words['page'] = lang('ActivityLog.pageInfo', ['current'=>'{current}', 'max'=>'{max}']);
?>
<header class="page-title-row">
    <h1><?= esc($title) ?></h1>
    <div class="management-actions">
        <button type="button" class="button secondary" data-activity-refresh><?= esc(lang('ActivityLog.refresh')) ?></button>
        <a class="button primary" data-activity-export data-url="<?= esc(base_url($prefix . '/export'), 'attr') ?>"
           aria-disabled="true"><?= esc(lang('ActivityLog.export')) ?></a>
    </div>
</header>
<section class="staff-directory" id="activity-workspace" data-plane="<?= $platform ? 'platform' : 'tenant' ?>"
         data-url="<?= esc(base_url($prefix . '/api'), 'attr') ?>"
         data-links="<?= esc(json_encode($links), 'attr') ?>" data-words="<?= esc(json_encode($words), 'attr') ?>">
    <?php if ($platform ? !isset($filters['event_types']) : !isset($filters['actions'], $filters['entity_types'])): ?>
        <p class="activity-state activity-state--error" role="alert"><?= esc(lang('ActivityLog.filtersUnavailable')) ?></p>
    <?php endif ?>
    <form class="activity-filters <?= $platform ? 'activity-filters--platform' : '' ?>" id="activity-filters">
        <?php foreach ($options as $field => [$id, $label, $all, $codes, $present]): ?>
            <div class="form-field">
                <label for="<?= $id ?>"><?= esc(lang('ActivityLog.' . $label)) ?></label>
                <select id="<?= $id ?>" name="<?= $field ?>">
                    <option value=""><?= esc(lang('ActivityLog.' . $all)) ?></option>
                    <?php foreach ($codes as $code): ?>
                        <option value="<?= esc($code, 'attr') ?>"><?= esc(ActivityPresentation::$present((string) $code)) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
        <?php endforeach ?>
        <div class="form-field">
            <label for="userFilter"><?= esc(lang('ActivityLog.user')) ?></label>
            <input type="search" id="userFilter" name="user" autocomplete="off" dir="auto"
                   placeholder="<?= esc(lang('ActivityLog.searchByUserName'), 'attr') ?>">
        </div>
        <div class="management-actions">
            <button type="submit" class="button primary"><?= esc(lang('ActivityLog.filter')) ?></button>
            <button type="reset" class="button secondary" hidden><?= esc(lang('Studio.reset')) ?></button>
        </div>
    </form>
    <p id="activity-pending" role="status" hidden><?= esc(lang('ActivityLog.unapplied')) ?></p>
    <div class="activity-counts" aria-live="polite" tabindex="-1">
        <span <?= $platform ? 'hidden' : '' ?>><?= esc(lang('ActivityLog.activities')) ?> <strong id="total-activities">—</strong></span>
        <span><?= esc(lang('ActivityLog.filtered')) ?> <strong id="filtered-activities">—</strong></span>
    </div>
    <div id="loadingState" class="activity-state" role="status"><?= esc(lang('ActivityLog.loadingActivities')) ?></div>
    <div class="activity-state activity-state--error" id="activity-error" role="alert" hidden>
        <p></p>
        <button class="button secondary" type="button" data-activity-refresh><?= esc(lang('Studio.retry')) ?></button>
    </div>
    <div class="activity-state" id="emptyState" hidden>
        <h2><?= esc(lang('ActivityLog.noActivitiesFound')) ?></h2>
        <p><?= esc(lang('ActivityLog.noActivitiesMatchFilters')) ?></p>
    </div>
    <table id="activitiesTable" class="studio-grid platform-table" data-grid-widths="23,22,35,20" data-stack-records
           aria-label="<?= esc($title, 'attr') ?>" hidden>
        <thead>
            <tr>
                <?php foreach ([$platform ? 'event' : 'activity', 'user', $platform ? 'route' : 'description', 'time'] as $key): ?>
                    <th scope="col" data-key="<?= esc($key) ?>"><?= esc($words[$key]) ?></th>
                <?php endforeach ?>
            </tr>
        </thead>
        <tbody id="activitiesTableBody"></tbody>
    </table>
    <footer class="staff-pagination" id="paginationContainer">
        <div>
            <button class="button secondary" id="prevPage" type="button" disabled><?= esc(lang('ActivityLog.previous')) ?></button>
            <span id="pageInfo" aria-live="polite"></span>
            <button class="button secondary" id="nextPage" type="button" disabled><?= esc(lang('ActivityLog.next')) ?></button>
        </div>
        <div class="form-field activity-size">
            <label for="pageSize"><?= esc(lang('ActivityLog.show')) ?></label>
            <select id="pageSize"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select>
        </div>
    </footer>
    <dialog class="activity-detail grid-reader" aria-labelledby="activity-detail-title">
        <header>
            <h2 id="activity-detail-title"></h2>
            <form method="dialog"><button class="button secondary" autofocus><?= esc(lang('Studio.close')) ?></button></form>
        </header>
        <dl></dl>
    </dialog>
</section>
