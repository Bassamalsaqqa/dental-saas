<?php
use App\Libraries\PatientAttachmentCatalog;

if (!isset($v4Can)) {
    include APPPATH.'Views/layouts/partials/view_permissions.php';
}
$patientKey = (int) $patient['id'];
$canManageFiles = $v4Can('patients', 'edit');
$limitBytes = (int) ($attachments_storage_limit_gb ?? 0) * 1024 ** 3;
$usedPercent = $limitBytes > 0 ? round(100 * ($attachments_storage_usage_bytes ?? 0) / $limitBytes) : 0;
$requested = !empty($attachment_requested);
$featured = $requested ? ($selected_attachment ?? null) : ($latest_imaging_attachment ?? null);
$preview = $requested ? ($selected_attachment_preview_src ?? null) : ($latest_imaging_preview_src ?? null);
$timelineReturn = 'patient/'.$patientKey.'?tab=timeline';
if (isset($return_to) && str_starts_with($return_to, $timelineReturn)
    && \App\Libraries\PatientHistoryReturn::isDestination($patientKey, $return_to)) {
    $timelineReturn = $return_to;
}
$files = $attachments ?? [];
$orderedFiles = [];
if ($featured) {
    $orderedFiles[(int) $featured['id']] = $featured;
}
foreach ($files as $file) {
    $orderedFiles[(int) $file['id']] = $file;
}
?>
<div id="attachments-content" class="tab-content<?= ($workspace_history['query']['tab'] ?? '') === 'attachments' ? '' : ' hidden' ?>">
    <?php if ($canManageFiles && !empty($attachment_result)): ?>
        <div class="form-notice <?= $attachment_result['success'] ? '' : 'form-notice--error' ?>"
             data-file-feedback role="<?= $attachment_result['success'] ? 'status' : 'alert' ?>" tabindex="-1">
            <?= esc($attachment_result['message']) ?>
        </div>
    <?php endif ?>
    <?php if ($requested && !$featured): ?>
        <section class="patient-file-unavailable" tabindex="-1" data-file-selection>
            <h3><?= esc(lang('UI.attachmentNotHere')) ?></h3>
            <a class="button secondary" href="<?= esc(base_url($timelineReturn), 'attr') ?>"><?= esc(lang('UI.attachmentBackToHistory')) ?></a>
        </section>
    <?php endif ?>

    <div class="patient-file-header">
        <h3><?= esc(lang('UI.patientAttachmentsTitle')) ?></h3>
        <?php if ($canManageFiles): ?>
            <a class="button secondary" href="#record-attachment-files"><?= esc(lang('UI.patientUploadFiles')) ?></a>
        <?php endif ?>
    </div>
    <?php if ($orderedFiles): ?>
        <ul class="patient-files" data-patient-record-list>
            <?php foreach ($orderedFiles as $fileId => $file):
                $emphasize = $fileId === (int) ($featured['id'] ?? 0);
                $filename = $file['original_name'] ?? lang('UI.patientAttachmentFallback');
                $created = (string) ($file['created_at'] ?? '');
                $category = PatientAttachmentCatalog::label((string) ($file['category'] ?? ''));
            ?>
                <li class="patient-record-row patient-file<?= $emphasize ? ' patient-file-featured' : '' ?>"
                    id="patient-file-<?= $fileId ?>" data-date="<?= esc(substr($created, 0, 10), 'attr') ?>"
                    <?php if ($emphasize && $requested): ?>tabindex="-1" data-file-selection<?php endif ?>>
                    <?php if ($emphasize && $preview): ?>
                        <img src="<?= esc($preview, 'attr') ?>" alt="<?= esc($filename, 'attr') ?>" loading="lazy" decoding="async">
                    <?php endif ?>
                    <div class="patient-file-details" data-filter-cell>
                        <?php if ($emphasize): ?>
                            <strong><?= esc(lang($requested ? 'UI.attachmentChosen' : 'UI.patientImagingWorkspaceLatestTitle')) ?></strong>
                        <?php endif ?>
                        <?php if ($emphasize && $requested): ?>
                            <p><bdi><?= esc($fullName ?? trim(($patient['first_name'] ?? '').' '.($patient['last_name'] ?? ''))) ?></bdi>
                                <?php if (!empty($patient['patient_id'])): ?> · <bdi><?= esc($patient['patient_id']) ?></bdi><?php endif ?>
                            </p>
                        <?php endif ?>
                        <h4><bdi><?= esc($filename) ?></bdi></h4>
                        <p>
                            <?php if ($category !== ''): ?><bdi><?= esc($category) ?></bdi> · <?php endif ?>
                            <bdi><?= $created !== '' ? esc(formatDateTime($created)) : '—' ?></bdi>
                            <?php if (isset($file['file_size'])): ?> · <bdi dir="ltr"><?= number_format($file['file_size'] / 1024, 1) ?> KB</bdi><?php endif ?>
                        </p>
                        <?php if (trim((string) ($file['notes'] ?? '')) !== ''): ?>
                            <p dir="auto"><?= esc($file['notes']) ?></p>
                        <?php endif ?>
                    </div>
                    <div class="patient-file-actions">
                        <?php if (PatientAttachmentCatalog::canPreview($file)): ?>
                            <a class="button secondary" href="<?= base_url('file/inline/'.$fileId) ?>" target="_blank" rel="noopener"
                               aria-label="<?= esc(lang('UI.patientOpenImaging').' · '.$filename, 'attr') ?>"><?= esc(lang('UI.patientOpenImaging')) ?></a>
                        <?php endif ?>
                        <a class="button secondary" href="<?= base_url('file/download/'.$fileId) ?>"
                           aria-label="<?= esc(lang('UI.patientDownload').' · '.$filename, 'attr') ?>"><?= esc(lang('UI.patientDownload')) ?></a>
                        <?php if ($canManageFiles): ?>
                            <form method="post" action="<?= base_url('patient/'.$patientKey.'/attachments/'.$fileId.'/delete') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
                                <input type="hidden" name="record_revision" value="<?= esc($file['record_revision'], 'attr') ?>">
                                <button type="submit" class="button destructive" disabled data-remove-file
                                        data-confirm-message="<?= esc(lang('UI.attachmentDeletePrompt', [$filename]), 'attr') ?>"
                                        aria-label="<?= esc(lang('UI.patientDelete').' · '.$filename, 'attr') ?>"><?= esc(lang('UI.patientDelete')) ?></button>
                            </form>
                        <?php endif ?>
                    </div>
                    <?php if ($emphasize && $requested): ?>
                        <a class="patient-file-return" href="<?= esc(base_url($timelineReturn), 'attr') ?>"><?= esc(lang('UI.attachmentBackToHistory')) ?></a>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
        <p class="patient-empty patient-filter-empty" role="status"><?= esc(lang('Studio.noMatchingRecords')) ?></p>
    <?php else: ?>
        <p class="patient-empty"><?= esc(lang('UI.patientNoAttachmentsYet')) ?></p>
    <?php endif ?>

    <?php if ($canManageFiles): ?>
        <form action="<?= base_url('patient/'.$patientKey.'/attachments/upload') ?>" method="post"
              enctype="multipart/form-data" class="patient-file-upload">
            <?= csrf_field() ?>
            <h3><?= esc(lang('UI.patientUploadFiles')) ?></h3>
            <?php if ($usedPercent >= 80): ?>
                <p class="form-notice"><?= esc(lang('UI.patientStorageWarningText', ['percent' => $usedPercent])) ?></p>
            <?php endif ?>
            <?= view('patient/partials/attachment_form_fields', [
                'inline_upload' => true,
                'upload_draft' => $attachment_result['draft'] ?? [],
                'attachment_category_options' => $attachment_category_options ?? [],
                'max_file_mb' => $attachments_max_file_mb ?? null,
            ]) ?>
            <button class="button primary" type="submit"><?= esc(lang('UI.patientUpload')) ?></button>
        </form>
    <?php endif ?>
</div>
