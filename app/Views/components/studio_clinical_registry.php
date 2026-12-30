<?php
helper('asset');
include APPPATH . 'Views/layouts/partials/view_permissions.php';
include APPPATH . 'Views/layouts/partials/studio_icons.php';

$exam = $kind === 'examination';
$module = $exam ? 'examinations' : 'treatments';
$canViewPatients = $v4Can('patients', 'view');
$canViewRegistry = $v4Can($module, 'view');
$queuePage = !$exam && $canViewRegistry ? ($accepted_page ?? null) : null;
$returnTo = $queuePage === null ? $module : 'treatments?accepted_page=' . (int) $queuePage;
$registry = [
    'kind' => $kind,
    'url' => base_url($exam ? 'examination/getExaminationsData' : 'treatment/get-treatments'),
    'base' => base_url($kind . '/'),
    'patientBase' => base_url('patient/'),
    'chartBase' => base_url('odontogram/'),
    'returnTo' => $returnTo,
    'selection' => $registry_selection ?? null,
    'can' => [
        'patient' => $canViewPatients,
        'edit' => $v4Can($module, 'edit'),
        'chart' => $canViewPatients,
        'print' => $canViewRegistry,
    ],
];
foreach ([
    'previousResults', 'requestDenied', 'openRecord', 'editRecord', 'printPdf', 'patient', 'chart',
    'close', 'loadingList', 'emptyList', 'listFailed', 'listSummary', 'listSummaryEmpty', 'previous', 'next',
    $exam ? 'searchClinicalRecords' : 'searchRecords', 'reviewRecord', 'retry', 'records', 'clinical',
] as $key) {
    $registry['labels'][$key] = lang('Studio.' . $key);
}
$registry['access'] = [
    'session' => lang('Studio.commandSession'),
    'disabled' => lang('Studio.commandAccountDisabled'),
    'context' => lang('Studio.contextChanged'),
    'forbidden' => lang('Studio.commandForbidden'),
];
$registry['labels']['reload'] = lang('ActivityLog.refresh');
$statuses = $exam ? ['pending', 'in_progress', 'completed', 'cancelled'] : ['active', 'completed', 'cancelled', 'on_hold'];
if ($exam) $registry['statuses']['entered_in_error'] = lang('ClinicalReview.errorStatus');
foreach ($statuses as $key) {
    $registry['statuses'][$key] = lang(($exam ? 'Examination.status_' : 'Treatment.status_values.') . $key);
}
foreach (['initial', 'periodic', 'emergency', 'follow_up'] as $key) {
    $registry['types'][$key] = lang('Examination.type_' . $key);
}
foreach (['ready_to_sign', 'overdue_draft', 'signed'] as $key) {
    $registry['documentation'][$key] = lang('Examination.documentation_' . $key);
}
// Reserve the draft label for record display.
$filterOptions = $exam ? $registry['documentation'] : $registry['statuses'];
$registry['documentation']['draft'] = lang('Studio.draft');
if ($exam) {
    $registry['statsUrl'] = base_url('examination/getExaminationStats');
}

$canCreate = $v4Can($module, 'create');
$createSource = $kind . '_quick_create';
$fieldsView = $exam ? 'examination/partials/studio_form_fields' : 'treatment/partials/studio_form_fields';
$retryModal = old('source_modal') === $createSource;
$emptyRoster = ($treatingDoctors ?? null) === [];
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['studio-forms', 'studio-clinical-registry', 'studio-create-dialog', 'studio-clinical-form'] as $style):
    $css = 'assets/css/' . $style . '.css'; ?>
<link rel="stylesheet" href="<?= base_url($css) ?>?v=<?= esc(asset_version($css)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php if ($registry['can']['print']): ?>
<template id="<?= $exam ? 'exam-print' : 'clinical-print' ?>"><?= view('components/clinical_print', ['printPath' => $kind]) ?></template>
<?php endif ?>
<div class="clinical-registry" id="clinical-registry">
    <header class="record-heading">
        <h1><?= esc(lang($exam ? 'Examination.examination_management' : 'Treatment.treatment_management')) ?></h1>
        <div class="records-actions">
            <?php if ($exam): ?>
                <a class="button secondary" href="<?= base_url('examination/calendar') ?>"><?= esc(lang('Studio.calendar')) ?></a>
            <?php endif ?>
            <?php if ($canCreate && !$emptyRoster): ?>
                <a class="button primary" data-registry-create href="<?= esc(workflow_context_url($kind . '/create', $returnTo)) ?>"><?= $studioIcon('plus') ?><?= esc(lang($exam ? 'Examination.new_examination' : 'Treatment.new_treatment')) ?></a>
            <?php endif ?>
        </div>
    </header>

    <?php $currentRegister = $module; require APPPATH.'Views/components/clinical_register_links.php'; ?>

    <?php // A failed roster lookup keeps the full-page link and only shows fields for a returned draft. ?>
    <?php if ($canCreate && ($emptyRoster || (!isset($treatingDoctors) && $retryModal))): ?>
        <?= view($fieldsView, array_merge($this->getData(), [
            'editing' => false, 'selected_patient' => null, 'reviewModalDraft' => $retryModal,
        ])) ?>
    <?php endif ?>
    <?php $notice = session('error') ?: ($error ?? ''); ?>
    <?php if ($notice): ?>
        <p class="form-notice form-notice--error" role="alert"><?= esc($notice) ?></p>
    <?php endif ?>

    <?php if ($exam): ?>
        <section class="registry-attention" aria-labelledby="clinical-queue-title">
            <h2 id="clinical-queue-title"><?= esc(lang('Examination.documentation_queue')) ?></h2>
            <div>
                <?php foreach (['ready_to_sign', 'overdue_draft'] as $queue):
                    $count = (int) ($documentation_queue[$queue . '_count'] ?? 0);
                ?>
                    <a href="<?= esc(base_url('examinations?documentation=' . $queue . '#clinical-records'), 'attr') ?>"
                       class="registry-task<?= $queue === 'overdue_draft' && $count > 0 ? ' registry-task--warning' : '' ?>"
                       data-documentation="<?= esc($queue, 'attr') ?>"<?= ($documentation_filter ?? '') === $queue ? ' aria-current="true"' : '' ?>>
                        <span><?= esc($filterOptions[$queue]) ?></span>
                        <strong><?= $count ?></strong>
                    </a>
                <?php endforeach ?>
            </div>
        </section>
    <?php elseif ($canViewRegistry && ($queuePage !== null || !empty($accepted_queue_unavailable) || !empty($accepted_treatment_queue['count']))):
        $queueCount = (int) ($accepted_treatment_queue['count'] ?? 0);
        $queueItems = $accepted_treatment_queue['items'] ?? [];
        $queueUrl = static fn(int $page): string => base_url('treatments?accepted_page=' . $page . '#accepted-treatments');
        $canBook = $v4Can('appointments', 'create');
    ?>
        <section class="registry-attention" id="accepted-treatments" tabindex="-1" aria-labelledby="clinical-queue-title">
            <header>
                <h2 id="clinical-queue-title">
                    <?= esc(lang('Treatment.unscheduled_queue')) ?>
                    <?php if ($queuePage !== null && $queueCount > 0): ?><bdi dir="ltr">(<?= $queueCount ?>)</bdi><?php endif ?>
                </h2>
                <?php if ($queuePage !== null): ?>
                    <a class="button secondary" href="#clinical-records"><?= esc(lang('Treatment.treatment_registry')) ?></a>
                <?php elseif ($queueCount > count($queueItems)): ?>
                    <a class="button secondary" href="<?= esc($queueUrl(1), 'attr') ?>"><?= esc(lang('Treatment.view_all_unscheduled', ['count' => $queueCount])) ?></a>
                <?php elseif ($queueCount): ?>
                    <span dir="ltr"><?= $queueCount ?></span>
                <?php endif ?>
            </header>
            <?php if (!empty($accepted_queue_unavailable)): ?>
                <p class="form-notice form-notice--error" role="alert"><?= esc(lang('Studio.listFailed')) ?></p>
                <a class="button secondary" href="<?= esc(base_url($returnTo . '#accepted-treatments'), 'attr') ?>"><?= esc(lang('Studio.retry')) ?></a>
            <?php elseif ($queueCount === 0): ?>
                <p><?= esc(lang('Treatment.no_unscheduled_treatments')) ?></p>
            <?php else: ?>
                <div>
                    <?php foreach ($queueItems as $item):
                        $patientName = trim(($item['first_name'] ?? '') . ' ' . ($item['last_name'] ?? ''));
                    ?>
                        <article class="registry-task registry-task--warning">
                            <a href="<?= esc(workflow_context_url('treatment/' . (int) $item['treatment_id'], $returnTo)) ?>">
                                <strong><?= esc($item['procedure_name'] ?? '') ?></strong>
                                <small><?= esc($patientName) ?></small>
                            </a>
                            <?php if ($canBook):
                                $booking = http_build_query([
                                    'patient_id' => (int) $item['patient_id'],
                                    'clinical_procedure_id' => (int) $item['procedure_id'],
                                    'appointment_type' => 'treatment',
                                    'return_to' => $returnTo,
                                ]); ?>
                                <a class="button secondary" href="<?= esc(base_url('appointment/create?' . $booking)) ?>" aria-label="<?= esc(lang('Studio.book') . ' · ' . $patientName . ' · ' . ($item['procedure_name'] ?? ''), 'attr') ?>"><?= esc(lang('Studio.book')) ?></a>
                            <?php endif ?>
                        </article>
                    <?php endforeach ?>
                </div>
                <?php if ($queuePage !== null && $queueCount > $accepted_treatment_queue['per_page']):
                    $offset = ($queuePage - 1) * $accepted_treatment_queue['per_page'];
                    $end = $offset + count($queueItems);
                ?>
                    <nav class="registry-pagination" aria-labelledby="clinical-queue-title">
                        <p><?= esc(strtr(lang('Studio.listSummary'), ['_START_' => $offset + 1, '_END_' => $end, '_TOTAL_' => $queueCount])) ?></p>
                        <?php if ($queuePage > 1): ?>
                            <a class="button secondary" rel="prev" href="<?= esc($queueUrl($queuePage - 1), 'attr') ?>"><?= esc(lang('Studio.previous')) ?></a>
                        <?php endif ?>
                        <?php if ($end < $queueCount): ?>
                            <a class="button secondary" rel="next" href="<?= esc($queueUrl($queuePage + 1), 'attr') ?>"><?= esc(lang('Studio.next')) ?></a>
                        <?php endif ?>
                    </nav>
                <?php endif ?>
            <?php endif ?>
        </section>
    <?php endif ?>

    <section class="record-panel registry-list" id="clinical-records" tabindex="-1" aria-labelledby="clinical-records-title">
        <header>
            <h2 id="clinical-records-title"><?= esc(lang($exam ? 'Examination.examinations_registry' : 'Treatment.treatment_registry')) ?></h2>
            <div class="records-actions">
                <button class="button secondary" type="button" data-registry-csv><?= esc(lang('Studio.exportCurrentRecords')) ?> · CSV</button>
                <button class="button secondary" type="button" data-registry-print><?= esc(lang('Studio.printPdf')) ?></button>
            </div>
        </header>
        <dl class="workspace-counts registry-counts">
            <?php if ($exam): ?>
                <?php foreach ([
                    'total_examinations' => 'card_total_examinations',
                    'pending_examinations' => 'card_pending',
                    'completed_examinations' => 'card_completed',
                    'today_examinations' => 'card_completed_today',
                    'emergency_examinations' => 'card_emergency',
                ] as $key => $label): ?>
                    <div><dt><?= esc(lang('Examination.' . $label)) ?></dt><dd data-clinical-stat="<?= $key ?>">—</dd></div>
                <?php endforeach ?>
            <?php else: ?>
                <?php foreach ([
                    'total_treatments' => $total_treatments ?? null,
                    'active_treatments' => $active_treatments ?? null,
                    'completed_treatments' => $completed_treatments ?? null,
                ] as $key => $count): ?>
                    <div><dt><?= esc(lang('Treatment.' . $key)) ?></dt><dd><?= $count === null ? '—' : (int) $count ?></dd></div>
                <?php endforeach ?>
            <?php endif ?>
        </dl>
        <p id="clinical-stats-error" class="registry-stats-error" role="status" hidden></p>
        <?php if (!empty($registry_expired)): ?>
            <p class="form-notice" role="status"><?= esc(lang('Studio.registryExpired')) ?></p>
        <?php endif ?>
        <form class="registry-controls" role="search">
            <div class="form-field">
                <label for="clinical-search"><?= esc(lang($exam ? 'Studio.searchClinicalRecords' : 'Studio.searchTreatmentRecords')) ?></label>
                <input type="search" id="clinical-search" autocomplete="off">
            </div>
            <div class="form-field">
                <label for="clinical-filter"><?= esc(lang($exam ? 'Examination.documentation_queue' : 'Treatment.status')) ?></label>
                <select id="clinical-filter" name="<?= $exam ? 'documentation_filter' : 'status' ?>">
                    <option value=""><?= esc(lang('Studio.all')) ?></option>
                    <?php foreach ($filterOptions as $key => $label): ?>
                        <option value="<?= esc($key, 'attr') ?>" <?= $exam && ($documentation_filter ?? '') === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field">
                <label for="clinical-sort"><?= esc(lang('Studio.sort')) ?></label>
                <select id="clinical-sort">
                    <option value="<?= $exam ? '0' : '3' ?>:desc"><?= esc(lang('Studio.newestFirst')) ?></option>
                    <option value="<?= $exam ? '0' : '3' ?>:asc"><?= esc(lang('Studio.oldestFirst')) ?></option>
                    <option value="<?= $exam ? '1' : '0' ?>:asc"><?= esc(lang('Studio.nameAsc')) ?></option>
                </select>
            </div>
            <div class="form-field">
                <label for="clinical-size"><?= esc(lang('Studio.pageSize')) ?></label>
                <select id="clinical-size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select>
            </div>
        </form>
        <p class="form-notice form-notice--error" id="clinical-error" role="alert" hidden></p>
        <button class="button secondary" id="clinical-retry" type="button" hidden><?= esc(lang('Studio.retry')) ?></button>
        <p class="registry-empty" id="clinical-loading" role="status"><?= esc(lang('Studio.loadingList')) ?></p>
        <p class="registry-empty" id="clinical-empty" hidden><?= esc(lang('Studio.emptyList')) ?></p>
        <?php
        $columns = $exam
            ? ['Examination.column_examination_id', 'Examination.column_patient', 'Examination.column_date_time',
                'Examination.column_type', 'Examination.status', 'Examination.documentation_queue', 'Studio.actions']
            : ['Studio.patientIdentity', 'Treatment.treatment_name', 'Treatment.tooth_number',
                'Treatment.start_date', 'Treatment.status', 'Studio.actions'];
        ?>
        <table data-stack-records class="studio-grid clinical-table" data-grid-widths="<?= $exam ? '14,20,12,12,11,13,18' : '24,25,8,13,12,18' ?>" id="clinical-table">
            <thead><tr>
                <?php foreach ($columns as $key): ?>
                    <th scope="col"><?= esc(lang($key)) ?></th>
                <?php endforeach ?>
            </tr></thead>
            <tbody></tbody>
        </table>
        <footer class="registry-pagination">
            <p id="clinical-count" aria-live="polite"></p>
            <div>
                <button class="button secondary" id="clinical-prev" type="button"><?= esc(lang('Studio.previous')) ?></button>
                <button class="button secondary" id="clinical-next" type="button"><?= esc(lang('Studio.next')) ?></button>
            </div>
        </footer>
    </section>
    <dialog class="registry-drawer" id="clinical-context" aria-labelledby="clinical-context-title">
        <header>
            <h2 id="clinical-context-title"></h2>
            <button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
        </header>
        <dl></dl>
        <nav></nav>
    </dialog>
</div>
<script type="application/json" id="clinical-config"><?= json_encode($registry, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php if ($canCreate && !empty($treatingDoctors)):
    $dialog = [
        'studioIcon' => $studioIcon,
        'tenantCreate' => true,
        'createId' => $kind . '-create-dialog',
        'createFormId' => $kind . '-form',
        'createTitle' => lang($exam ? 'Examination.new_examination_title' : 'Treatment.create_new_treatment'),
        'createAction' => base_url($kind . '/store'),
        'createSource' => $createSource,
        'createReturn' => $returnTo,
        'createContext' => ['appointment_id' => $selected_appointment_id ?? ''],
        'createFields' => $fieldsView,
        'createData' => array_merge($this->getData(), ['editing' => false, 'selected_patient' => null]),
        'createFullPage' => base_url($kind . '/create?return_to=' . rawurlencode($returnTo)),
        'createSubmit' => lang($exam ? 'Examination.create_examination' : 'Treatment.create_treatment'),
    ];
    if (!$exam) {
        $dialog['createContext']['examination_id'] = $selected_examination_id ?? '';
    } elseif ($canViewPatients) {
        $dialog['createSecondary'] = ['name' => 'after_save', 'value' => 'odontogram', 'label' => lang('Examination.create_and_open_chart')];
    }
    $formScript = $exam ? 'assets/js/studio-clinical-form.js' : 'assets/js/studio-treatment-form.js';
    ?>
    <?= view('components/studio_native_create_dialog', $dialog) ?>
    <script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
    <script src="<?= base_url($formScript) ?>?v=<?= esc(asset_version($formScript)) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if ($exam): ?>
<script>
document.getElementById('clinical-filter').addEventListener('change', ({target}) => {
    for (const link of document.querySelectorAll('#clinical-registry a[data-documentation]')) {
        if (link.dataset.documentation === target.value) link.setAttribute('aria-current', 'true');
        else link.removeAttribute('aria-current');
    }
    // After clearing a queue, its link must apply the filter again, not just scroll.
    const url = new URL(location.href);
    if (target.value) url.searchParams.set('documentation', target.value);
    else url.searchParams.delete('documentation');
    history.replaceState(history.state, '', url);
});
</script>
<?php endif ?>
<script src="<?= base_url('assets/js/studio-clinical-registry.js') ?>?v=<?= esc(asset_version('assets/js/studio-clinical-registry.js')) ?>" defer></script>
<?= $this->endSection() ?>
