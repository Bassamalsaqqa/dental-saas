<?php
use App\Libraries\PlatformPage;

helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$caption = static fn(string $key) => esc(lang('Studio.' . $key));
$terms = \App\Services\PlatformPlanEditor::TERMS;
$states = ['pending','approved','rejected'];
$period = static fn($value) => in_array($value, $terms, true) ? lang('Studio.' . $value) : lang('Studio.unknown');
$state = static fn($value) => in_array($value, $states, true) ? lang('Studio.platformStatus_' . $value) : lang('Studio.unknown');
$filters = $requestFilters + ['page'=>$paging->number > 1 ? $paging->number : null];
$base = static fn(string $path, array $query) => base_url(PlatformPage::path('plan-requests' . $path, $query));
$listUrl = $base('', $filters);
$canQueue = $requestPlans && $requestClinics;
$queueError = $canQueue && session('queue_request_error') === true;
$selected = $requestDetails[$selectedRequest] ?? null;
// Isolate each immutable number in mixed Arabic and Latin labels, including native text options.
$identified = static fn(?string $name, ?int $id) => ($name ?? lang('ActivityLog.notAvailable'))
    . ($id ? " · \u{2066}#" . $id . "\u{2069}" : '');
$reviewRows = [];
foreach ($requestDetails as $key=>$row) {
    $unavailable = '';
    if ($row['status'] === 'pending') {
        if ($row['requested_status'] !== 'active' || $row['requested_plan_name'] === null) {
            $unavailable = lang('Studio.platformPlanUnavailable');
        } elseif (!in_array($row['requested_duration'], $terms, true)) {
            $unavailable = lang('Studio.platformTermUnavailable');
        }
    }
    $reviewRows[$key] = [
        'id'=>(int) $key, 'clinic'=>$identified($row['clinic_name'] ?? lang('UI.cpClinicFallback'), (int) $row['clinic_id']),
        'from'=>$identified($row['current_plan_name'], (int) $row['current_plan_id']),
        'plan'=>$identified($row['requested_plan_name'], (int) $row['requested_plan_id']),
        'unavailable'=>$unavailable,
        'planId'=>(int) $row['requested_plan_id'], 'duration'=>$row['requested_duration'],
        'period'=>$period($row['requested_duration']), 'created'=>$row['created_at'] ?? '',
        'status'=>$state($row['status']), 'reason'=>$row['decision_reason'] ?? '',
    ];
    $actions = match ($row['status']) {
        'pending'=>$unavailable === '' ? ['approve','reject'] : ['reject'],
        'approved','rejected'=>['delete'],
        default=>[],
    };
    foreach ($actions as $action) $reviewRows[$key]['actions'][$action] = $base('/' . (int) $key . '/' . $action, $filters);
}
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<?php foreach (['forms','platform-operations'] as $sheet):
    $src = 'assets/css/studio-' . $sheet . '.css'; ?>
    <link rel="stylesheet" href="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1 id="requests-heading" tabindex="-1"><?= esc(lang('UI.cpRequests')) ?></h1>
    <nav class="platform-task-actions">
        <a class="button secondary" href="<?= base_url('controlplane/plans') ?>"><?= esc(lang('UI.cpPlans')) ?></a>
        <?php if ($canQueue): ?>
            <button class="button primary" type="button" data-queue-request>
                <?= $studioIcon('plus') ?> <?= $caption('platformQueueRequest') ?>
            </button>
        <?php else: ?>
            <a class="button primary" href="<?= base_url($requestClinics ? 'controlplane/plans/create' : 'controlplane/onboarding/clinic/create') ?>">
                <?= $caption($requestClinics ? 'planCreate' : 'platformCreateClinic') ?>
            </a>
        <?php endif ?>
    </nav>
</header>
<?php if (session('error') && !$queueError && !$selected): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(session('error')) ?></p>
<?php elseif ($selectedRequest && !$selected && !session('error')): ?>
    <p class="form-notice" role="status"><?= $caption('platformRequestGone') ?></p>
<?php endif ?>
<nav class="platform-request-counts" aria-label="<?= esc(lang('UI.cpRequests'), 'attr') ?>">
    <?php foreach (['total', ...$states] as $key):
        $filter = $key === 'total' ? '' : $key;
        $current = $requestFilters['request_status'] === $filter && $requestFilters['request_q'] === '';
    ?>
        <a href="<?= esc($base('', ['request_status'=>$filter]), 'attr') ?>" <?= $current ? 'aria-current="page"' : '' ?>>
            <?= $caption($filter ? 'platformStatus_' . $key : 'platformAllRequests') ?>
            <bdi><?= number_format((int) ($requestStats[$key] ?? 0)) ?></bdi>
        </a>
    <?php endforeach ?>
</nav>
<section class="form-section platform-request-workspace">
    <form class="platform-request-filters" method="get" action="<?= base_url('controlplane/plan-requests') ?>">
        <div class="form-field">
            <label for="request-search"><?= $caption('platformFindRequests') ?></label>
            <input id="request-search" type="search" name="request_q" dir="auto" value="<?= esc($requestFilters['request_q'],'attr') ?>">
        </div>
        <div class="form-field">
            <label for="request-status"><?= $caption('status') ?></label>
            <select id="request-status" name="request_status">
                <option value=""><?= $caption('all') ?></option>
                <?php foreach ($states as $status): ?>
                    <option value="<?= $status ?>" <?= $requestFilters['request_status'] === $status ? 'selected' : '' ?>>
                        <?= esc($state($status)) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <button class="button primary" type="submit"><?= $caption('filter') ?></button>
        <?php if ($requestFilters['request_status'] !== '' || $requestFilters['request_q'] !== ''): ?>
            <a class="button secondary" href="<?= base_url('controlplane/plan-requests') ?>"><?= $caption('reset') ?></a>
        <?php endif ?>
    </form>
    <?php if (!$planRequests): ?>
        <p class="records-note"><?= $caption('emptyList') ?></p>
    <?php else: ?>
        <table class="studio-grid platform-request-table" data-stack-records data-grid-widths="25,26,16,18,15"
               aria-label="<?= esc(lang('UI.cpRequests'), 'attr') ?>">
            <thead><tr>
                <?php foreach (['platformClinic','platformRequestedChange','status','platformRequestedAt','actions'] as $label): ?>
                    <th scope="col"><?= $caption($label) ?></th>
                <?php endforeach ?>
            </tr></thead>
            <tbody>
            <?php foreach ($planRequests as $row):
                $id = (int) $row['id'];
                $record = $reviewRows[$id];
                $url = $base('', ['request_id'=>$id] + $filters);
            ?>
                <tr id="request-<?= $id ?>" data-request-row>
                    <td>
                        <bdi><?= esc($record['clinic']) ?></bdi>
                        <small><?= $caption('platformRequestNumber') ?> <bdi dir="ltr">#<?= $id ?></bdi></small>
                    </td>
                    <td>
                        <strong><bdi><?= esc($record['plan']) ?></bdi> · <?= esc($record['period']) ?></strong>
                        <?php if ($record['unavailable']): ?>
                            <small class="platform-request-blocked"><?= esc($record['unavailable']) ?></small>
                        <?php endif ?>
                        <small><?= $caption('platformFromPlan') ?> · <bdi><?= esc($record['from']) ?></bdi></small>
                    </td>
                    <td>
                        <span class="platform-request-status <?= $row['status'] === 'pending' ? 'platform-request-status--pending' : '' ?>">
                            <?= esc($record['status']) ?>
                        </span>
                    </td>
                    <td><bdi dir="ltr"><?= esc($record['created']) ?></bdi></td>
                    <td>
                        <a class="button secondary" data-review-request="<?= $id ?>" href="<?= esc($url, 'attr') ?>">
                            <?= $caption('platformReviewRequest') ?><span class="sr-only"> #<?= $id ?></span>
                        </a>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <?= view('control_plane/partials/page_links', [
            'paging'=>$paging, 'sectionTitle'=>lang('UI.cpRequests'), 'sectionPath'=>'plan-requests', 'pageFilters'=>$requestFilters,
        ]) ?>
    <?php endif ?>
</section>
<?php require __DIR__ . '/partials/request_review.php' ?>
<?php if ($canQueue): ?>
    <dialog id="platform-request-queue" class="help-dialog" aria-labelledby="queue-request-title" <?= $queueError ? 'data-reopen' : '' ?>>
        <header>
            <h2 id="queue-request-title"><?= $caption('platformQueueRequest') ?></h2>
            <button class="icon-button" type="button" data-close aria-label="<?= $caption('close') ?>"><?= $studioIcon('close') ?></button>
        </header>
        <form class="studio-form platform-queue-form" action="<?= esc($listUrl, 'attr') ?>" method="post">
            <?= csrf_field() ?>
            <?php if ($queueError): ?>
                <p class="form-notice form-notice--error" role="alert" tabindex="-1"><?= esc(session('error')) ?></p>
            <?php endif ?>
            <?php foreach ([
                'clinic'=>['clinic_id','platformClinic',$requestClinics,'platformClinicPicker'],
                'plan'=>['requested_plan_id','platformTargetPlan',$requestPlans,'platformPlanPicker'],
            ] as $field=>[$name,$text,$choices,$picker]): ?>
                <div class="form-field">
                    <label for="queue-<?= $field ?>"><?= $caption($text) ?></label>
                    <?= view('control_plane/partials/directory_select', [
                        'fieldId'=>'queue-' . $field, 'fieldName'=>$name, 'choices'=>$choices,
                        'selectedId'=>$queueError ? (int) old($name) : 0, 'required'=>true,
                        'emptyLabel'=>lang('Studio.chooseOption'), 'pickerLabel'=>'Studio.' . $picker,
                    ]) ?>
                </div>
            <?php endforeach ?>
            <div class="form-field">
                <label for="queue-duration"><?= $caption('platformDuration') ?></label>
                <select id="queue-duration" name="requested_duration" required>
                    <option value=""><?= $caption('chooseOption') ?></option>
                    <?php foreach ($terms as $term): ?>
                        <option value="<?= $term ?>" <?= $queueError && old('requested_duration') === $term ? 'selected' : '' ?>>
                            <?= $caption($term) ?>
                        </option>
                    <?php endforeach ?>
                </select>
            </div>
            <button class="button primary" type="submit"><?= $caption('platformQueueRequest') ?></button>
        </form>
    </dialog>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php foreach (['studio-patient-picker','studio-platform-requests'] as $script):
    $src = 'assets/js/' . $script . '.js'; ?>
    <script src="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>" defer></script>
<?php endforeach ?>
<?= $this->endSection() ?>
