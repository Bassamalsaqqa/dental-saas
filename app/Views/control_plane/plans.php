<?php
use App\Libraries\PlatformPage;
use App\Services\PlatformPlanEditor;

helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$label = static fn(string $key) => esc(lang('Studio.' . $key));
$createPath = PlatformPage::path('plans/create', $filters);
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<?php foreach (['forms','management','create-dialog'] as $sheet):
    $src = 'assets/css/studio-' . $sheet . '.css'; ?>
    <link rel="stylesheet" href="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1><?= esc(lang('UI.cpPlans')) ?></h1>
    <a id="plan-create" class="button primary" data-native-create="platform-plan-create-dialog" href="<?= esc(base_url($createPath), 'attr') ?>">
        <?= $studioIcon('plus') ?> <?= $label('planCreate') ?>
    </a>
</header>
<?php if ($error): ?><p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($error) ?></p><?php endif ?>
<?php if ($saved && !in_array((int) $saved['id'], array_map('intval', array_column($plans, 'id')), true)): ?>
    <a class="button secondary" id="plan-<?= (int) $saved['id'] ?>" autofocus
       href="<?= esc(base_url(PlatformPage::path('plans/' . (int) $saved['id'] . '/edit', $filters)), 'attr') ?>">
        <?= $label('planEdit') ?> · <bdi><?= esc($saved['name']) ?></bdi>
    </a>
<?php endif ?>
<section class="staff-directory">
    <form method="get" action="<?= base_url('controlplane/plans') ?>" class="platform-plan-filters">
        <div class="form-field">
            <label for="plan-search"><?= $label('planName') ?></label>
            <input id="plan-search" type="search" dir="auto" name="q" value="<?= esc($filters['q'], 'attr') ?>">
        </div>
        <div class="form-field">
            <label for="plan-filter-status"><?= esc(lang('UserRole.status')) ?></label>
            <select id="plan-filter-status" name="status">
                <option value=""><?= $label('all') ?></option>
                <?php foreach (['active','inactive'] as $status): ?>
                    <option value="<?= $status ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>>
                        <?= esc(lang('UserRole.' . $status)) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="form-field">
            <label for="plan-filter-duration"><?= $label('planDuration') ?></label>
            <select id="plan-filter-duration" name="duration">
                <option value=""><?= $label('planAllTerms') ?></option>
                <?php foreach (PlatformPlanEditor::TERMS as $duration): ?>
                    <option value="<?= $duration ?>" <?= $filters['duration'] === $duration ? 'selected' : '' ?>>
                        <?= $label($duration) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <button type="submit" class="button primary"><?= $label('filter') ?></button>
        <?php if ($filters['q'] !== '' || $filters['status'] || $filters['duration']): ?>
            <a class="button secondary" href="<?= base_url('controlplane/plans') ?>"><?= $label('reset') ?></a>
        <?php endif ?>
    </form>
    <?php if (!$plans): ?>
        <div class="staff-empty"><?= $label('noMatchingRecords') ?></div>
    <?php else: ?>
        <div class="grid-scroll">
        <table class="studio-grid platform-table" data-stack-records aria-label="<?= esc(lang('UI.cpPlans'), 'attr') ?>">
            <thead>
                <tr>
                    <?php foreach (['planName','planPrice','planLimits','planSubscriptions','status','actions'] as $column): ?>
                        <th scope="col"><?= $label($column) ?></th>
                    <?php endforeach ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($plans as $plan):
                    $id = (int) $plan['id'];
                    $summary = PlatformPlanEditor::summary($plan);
                    $active = $plan['status'] === 'active';
                    $count = (int) ($usage[$id] ?? 0);
                    $edit = esc(base_url(PlatformPage::path("plans/$id/edit", $filters)), 'attr');
                    $revision = PlatformPlanEditor::revision($plan);
                    $nextStatus = lang('UserRole.' . ($active ? 'inactive' : 'active'));
                ?>
                    <tr data-platform-row>
                        <td>
                            <a id="plan-<?= $id ?>" class="platform-primary" href="<?= $edit ?>" <?= (int) ($saved['id'] ?? 0) === $id ? 'autofocus' : '' ?>>
                                <bdi><?= esc($plan['name']) ?></bdi>
                            </a>
                            <small dir="ltr">#<?= $id ?></small>
                        </td>
                        <td>
                            <strong><bdi><?= esc($summary['price']) ?></bdi></strong>
                            <?php if ($summary['term'] !== ''): ?><small><?= esc($summary['term']) ?></small><?php endif ?>
                        </td>
                        <td>
                            <?php foreach ($summary['limits'] as $title=>$value): ?>
                                <small><?= $label($title) ?> · <bdi><?= esc($value) ?></bdi></small>
                            <?php endforeach ?>
                        </td>
                        <td><?= $count ?></td>
                        <td><span class="staff-badge <?= $active ? '' : 'inactive' ?>"><?= esc(lang('UserRole.' . $plan['status'])) ?></span></td>
                        <td>
                            <div class="workspace-action-menu">
                                <?= view('components/studio_row_menu_trigger', [
                                    'rowMenuLabel'=>lang('Studio.actions') . ' · ' . $plan['name'], 'rowMenuId'=>"plan-menu-$id",
                                ]) ?>
                                <nav id="plan-menu-<?= $id ?>" popover="auto" data-studio-menu-panel>
                                    <a class="button secondary" href="<?= $edit ?>"><?= esc(lang('UserRole.edit')) ?></a>
                                    <button type="button" class="button secondary" data-management-action data-method="POST"
                                            data-url="<?= base_url("controlplane/plans/$id/toggle") ?>" data-encoding="form"
                                            data-plan-revision="<?= $revision ?>"
                                            data-confirm="<?= esc(lang('Studio.planToggleConfirm', [$plan['name'], $nextStatus]), 'attr') ?>">
                                        <?= esc(lang('UserRole.' . ($active ? 'deactivate' : 'activate'))) ?>
                                    </button>
                                    <?php if (!$count): ?>
                                        <button type="button" class="button destructive" data-management-action data-method="POST"
                                                data-url="<?= base_url("controlplane/plans/$id/delete") ?>" data-encoding="form"
                                                data-plan-revision="<?= $revision ?>" data-require-typing="DELETE"
                                                data-confirm="<?= esc($plan['name'] . ' · ' . lang('Studio.planDeleteHelp'), 'attr') ?>">
                                            <?= esc(lang('UserRole.delete')) ?>
                                        </button>
                                    <?php endif ?>
                                </nav>
                            </div>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
        </div>
        <?= view('control_plane/partials/page_links', [
            'paging'=>$paging, 'pageFilters'=>$filters, 'sectionPath'=>'plans', 'sectionTitle'=>lang('UI.cpPlans'),
        ]) ?>
    <?php endif ?>
</section>
<?= view('users/partials/studio_action_dialog') ?>
<?= view('components/studio_native_create_dialog', [
    'studioIcon'=>$studioIcon, 'createId'=>'platform-plan-create-dialog', 'createFormId'=>'platform-plan-form',
    'createTitle'=>lang('Studio.planCreate'), 'createAction'=>base_url(PlatformPage::path('plans', $filters)),
    'createSource'=>'studio_platform_plan_create', 'createReturn'=>PlatformPage::path('plans', $filters),
    'createFields'=>'control_plane/partials/studio_plan_fields', 'createData'=>compact('planEditor', 'planErrors') + ['plan'=>null],
    'createFullPage'=>base_url($fullPagePath ?? $createPath), 'createSubmit'=>lang('Studio.planCreate'),
]) ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-management.js') ?>?v=<?= esc(asset_version('assets/js/studio-management.js')) ?>" defer></script>
<?php if (isset($languageRetry)): ?>
    <script src="<?= base_url('assets/js/studio-plan-recovery.js') ?>?v=<?= esc(asset_version('assets/js/studio-plan-recovery.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
