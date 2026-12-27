<?php
if (!isset($v4Can) || !is_callable($v4Can)) {
    if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
        include APPPATH . 'Views/layouts/partials/view_permissions.php';
    } else {
        $v4Can = function_exists('has_permission')
            ? static fn(string $module, string $action): bool => (bool) has_permission($module, $action)
            : static fn(string $module, string $action): bool => false;
    }
}
$detailsError = function_exists('session') ? session('error') : null;
$detailsError = is_string($detailsError) && $detailsError !== '' ? $detailsError : null;
?>
<div id="details-content" class="tab-content" role="tabpanel" aria-labelledby="details-tab">
    <?php if (empty($patientWorkspaceErrorShown) && $detailsError !== null): ?>
        <p class="form-notice form-notice--error" role="alert"><?= esc($detailsError) ?></p>
    <?php endif ?>
    <p class="medical-assessment-note" role="note"><?= esc(lang('Studio.medicalAssessmentNotice')) ?></p>
    <div class="patient-details-layout">
        <div class="patient-details-main">
            <?php if ($hasStructuredMedicalAlerts || ($patient['medical_history'] ?? '') !== ''
                || ($patient['allergies'] ?? '') !== '' || ($patient['notes'] ?? '') !== ''): ?>
                <section class="patient-compact-card patient-compact-card-alerts" aria-labelledby="patient-medical-details">
                    <h3 class="patient-compact-title" id="patient-medical-details" tabindex="-1"><?= esc(lang('UI.patientMedicalInformation')) ?></h3>
                    <?php if ($hasStructuredMedicalAlerts): ?>
                        <div class="patient-alert-grid">
                            <?php foreach ($activeMedicalAlerts as $alert): ?>
                                <article class="patient-alert-tile">
                                    <h4 class="patient-alert-title"><?= esc($alert['label']) ?></h4>
                                    <?php if (($alert['details'] ?? '') !== ''): ?>
                                        <p class="patient-alert-copy" dir="auto"><?= nl2br(esc($alert['details'])) ?></p>
                                    <?php endif ?>
                                </article>
                            <?php endforeach ?>
                        </div>
                    <?php endif ?>
                    <?php foreach (['medical_history'=>'patientLegacyMedicalHistory', 'allergies'=>'patientLegacyAllergies', 'notes'=>'patientNotesTitle'] as $field=>$heading):
                        if (($patient[$field] ?? '') === '') continue; ?>
                        <section class="patient-medical-section">
                            <h4><?= esc(lang('UI.'.$heading)) ?></h4>
                            <p class="patient-note-panel<?= $field === 'notes' ? ' patient-note-panel-soft' : '' ?>" dir="auto"><?= nl2br(esc($patient[$field])) ?></p>
                        </section>
                    <?php endforeach ?>
                </section>
            <?php endif ?>

            <section class="patient-compact-card patient-compact-card-clinical">
                <header class="patient-preview-card-header">
                    <h3 class="patient-compact-title"><?= esc(lang('UI.patientCurrentOdontogramTitle')) ?></h3>
                    <a href="<?= esc(workflow_context_url('odontogram/'.$patient['id'], $patientContextReturnTo), 'attr') ?>" class="button secondary">
                        <?= esc(lang('UI.patientOpenFullChart')) ?>
                    </a>
                </header>
                <?php if (!empty($odontogram) && $miniOdontogramInlineSvg !== ''): ?>
                    <div class="patient-preview-frame">
                        <div class="patient-odontogram-mini-svg">
                            <?= $miniOdontogramInlineSvg ?>
                        </div>
                    </div>
                <?php else: ?>
                    <p class="patient-preview-empty"><?= esc(lang(!empty($chart_invalid) ? 'Studio.chartConflict' : 'UI.patientNoOdontogramPreview')) ?></p>
                <?php endif ?>
                <?php if (!empty($odontogram) && empty($chart_invalid)): ?>
                    <div class="patient-preview-metrics">
                        <?php foreach (['healthy_count'=>'UI.patientHealthy','total_conditions'=>'Studio.chartRecordedEntries','needs_attention'=>'Studio.chartNeedsAttention'] as $metric=>$label): ?>
                            <span class="patient-preview-metric"><strong><?= (int) ($odontogram_stats[$metric] ?? 0) ?></strong> <?= esc(lang($label)) ?></span>
                        <?php endforeach ?>
                    </div>
                <?php endif ?>
            </section>

            <?php if (!empty($attachments_enabled)): ?>
                <section class="patient-compact-card patient-latest-image">
                    <header class="patient-preview-card-header">
                        <h3 class="patient-compact-title"><?= esc(lang('UI.patientLatestImagingTitle')) ?></h3>
                        <?php if (!empty($latestImagingAttachment['id'])): ?>
                            <a class="button secondary" href="<?= esc(base_url('patient/'.(int) $patient['id'].'?tab=attachments&attachment_id='.(int) $latestImagingAttachment['id']), 'attr') ?>">
                                <?= esc(lang('UI.patientOpenImaging')) ?>
                            </a>
                        <?php else: ?>
                            <button type="button" class="button secondary" data-patient-tab="attachments"><?= esc(lang('UI.patientOpenImagingWorkspace')) ?></button>
                        <?php endif ?>
                    </header>
                    <?php if (!empty($latestImagingAttachment)): ?>
                        <figure>
                            <?php if (!empty($latestImagingPreviewSrc)): ?>
                                <img loading="lazy" decoding="async" src="<?= esc($latestImagingPreviewSrc, 'attr') ?>"
                                     alt="<?= esc($latestImagingAttachment['original_name'] ?? lang('UI.patientLatestImagingTitle'), 'attr') ?>"
                                     class="patient-imaging-preview-image">
                            <?php else: ?>
                                <p class="patient-preview-empty"><?= esc(lang('UI.patientImagingPreviewUnavailable')) ?></p>
                            <?php endif ?>
                            <figcaption>
                                <bdi><?= esc(\App\Libraries\PatientAttachmentCatalog::label($latestImagingAttachment['category'] ?? '')) ?></bdi>
                                <bdi><?= esc($latestImagingAttachment['original_name'] ?? '') ?></bdi>
                                <?php if (!empty($latestImagingAttachment['created_at'])): ?><bdi><?= esc(formatDateTime($latestImagingAttachment['created_at'])) ?></bdi><?php endif ?>
                            </figcaption>
                        </figure>
                    <?php else: ?>
                        <p class="patient-preview-empty"><?= esc(lang('UI.patientNoImagingPreview')) ?></p>
                    <?php endif ?>
                </section>
            <?php endif ?>
        </div>
        <aside class="patient-details-sidebar">
            <section class="patient-compact-card patient-compact-card-profile">
                <h3 class="patient-compact-title"><?= esc(lang('UI.patientChartSection')) ?></h3>
                <dl class="patient-file-facts">
                    <?php foreach ($patientFileFacts as [$label,$value]): ?>
                        <div>
                            <dt><?= esc($label) ?></dt>
                            <dd><bdi><?= esc($value) ?></bdi></dd>
                        </div>
                    <?php endforeach ?>
                </dl>
            </section>
            <section class="patient-compact-card patient-compact-card-history">
                <header class="patient-preview-card-header">
                    <h3 class="patient-compact-title"><?= esc(lang('UI.patientChartHistoryTitle')) ?></h3>
                    <?php if ($snapshotPreviewRows): ?>
                        <a href="<?= esc(workflow_context_url('patient/'.$patient['id'].'/odontogram-versions', $patientContextReturnTo), 'attr') ?>" class="button secondary">
                            <?= esc(lang('UI.patientChartHistoryOpenAll')) ?>
                        </a>
                    <?php endif ?>
                </header>
                <?php if ($snapshotPreviewRows): ?>
                    <div class="patient-snapshot-list">
                        <?php foreach ($snapshotPreviewRows as $snapshotItem): ?>
                            <article class="patient-snapshot-item">
                                <div class="patient-snapshot-item-topline">
                                    <strong><?= esc($snapshotItem['label']) ?></strong>
                                    <bdi class="patient-snapshot-date"><?= esc(lang('UI.patientSnapshotCapturedOn',
                                        ['date'=>!empty($snapshotItem['created_at']) ? formatDateTime($snapshotItem['created_at']) : '—'])) ?></bdi>
                                </div>
                                <?php if (trim((string) $snapshotItem['raw_label']) !== ''): ?>
                                    <p dir="auto"><?= esc($snapshotItem['raw_label']) ?></p>
                                <?php endif ?>
                                <p class="patient-snapshot-copy"><?= esc(lang('UI.patientSnapshotTeethAffected', ['count'=>(int) $snapshotItem['count']])) ?></p>
                                <?php if (!empty($snapshotItem['id'])): ?>
                                    <a href="<?= esc(workflow_context_url('patient/'.$patient['id'].'/odontogram-versions/'.$snapshotItem['id'], $patientContextReturnTo), 'attr') ?>">
                                        <?= esc(lang('UI.patientChartHistoryOpenSelected')) ?>
                                    </a>
                                <?php endif ?>
                                <?php if (!empty($snapshotItem['source_url'])): ?>
                                    <a href="<?= esc($snapshotItem['source_url'], 'attr') ?>"><?= esc(lang('UI.patientChartHistoryOpenSource')) ?></a>
                                <?php endif ?>
                            </article>
                        <?php endforeach ?>
                    </div>
                <?php else: ?>
                    <p><?= esc(lang('UI.patientNoChartSnapshots')) ?></p>
                <?php endif ?>
            </section>
            <?php if ($v4Can('patients', 'edit')):
                $patientStatus = strtolower((string) ($patient['status'] ?? 'active'));
                $canDeletePatient = $v4Can('patients', 'delete');
                $archive = $patientStatus === 'active' && !empty($removal_revision) && $canDeletePatient;
                $restore = $patientStatus === 'inactive' && !empty($restore_revision) && $canDeletePatient;
                $summaryKey = $patientStatus === 'inactive'
                    ? ($restore ? 'PatientRecovery.restore' : 'PatientRecovery.inactiveTitle')
                    : 'PatientRecovery.review';
            ?>
                <details class="patient-compact-card"<?= $detailsError !== null ? ' open' : '' ?>>
                    <summary class="button secondary"><?= esc(lang($summaryKey)) ?></summary>
                    <?php if ($patientStatus === 'inactive'): ?>
                        <p><?= esc(lang('PatientRecovery.inactiveNote')) ?></p>
                        <?php if ($restore): ?>
                            <form class="patient-form-stack" method="post" action="<?= base_url('patient/' . (int) $patient['id'] . '/update') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
                                <input type="hidden" name="record_revision" value="<?= esc($restore_revision, 'attr') ?>">
                                <input type="hidden" name="file_action" value="restore">
                                <strong><bdi><?= esc($fullName) ?></bdi> · <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi></strong>
                                <p><?= esc(lang('PatientRecovery.restoreEffect')) ?></p>
                                <button type="submit" class="button secondary"><?= esc(lang('PatientRecovery.restore')) ?></button>
                            </form>
                        <?php elseif (!$canDeletePatient): ?>
                            <p><?= esc(lang('PatientRecovery.needRestorePermission')) ?></p>
                        <?php else: ?>
                            <p><?= esc(lang('PatientRecovery.restoreUnavailable')) ?></p>
                        <?php endif ?>
                    <?php else: ?>
                        <p><?= esc(lang('PatientRecovery.separate')) ?></p>
                        <p><?= esc(lang('PatientRecovery.linked')) ?></p>
                        <?php if ($archive): ?>
                            <form class="patient-form-stack" method="post" action="<?= base_url('patient/' . (int) $patient['id'] . '/update') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
                                <input type="hidden" name="record_revision" value="<?= esc($removal_revision, 'attr') ?>">
                                <input type="hidden" name="file_action" value="archive">
                                <strong><bdi><?= esc($fullName) ?></bdi> · <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi></strong>
                                <p><?= esc(lang('PatientRecovery.archiveEffect')) ?></p>
                                <label for="archive-reason"><?= esc(lang('PatientRecovery.reason')) ?></label>
                                <select name="archive_reason" id="archive-reason" required>
                                    <option value=""><?= esc(lang('PatientRecovery.choose')) ?></option>
                                    <option value="duplicate"><?= esc(lang('PatientRecovery.duplicate')) ?></option>
                                    <option value="mistake"><?= esc(lang('PatientRecovery.mistake')) ?></option>
                                </select>
                                <button type="submit" class="button secondary"><?= esc(lang('PatientRecovery.archive')) ?></button>
                            </form>
                        <?php elseif ($patientStatus === 'active' && !$canDeletePatient): ?>
                            <p><?= esc(lang('PatientRecovery.needArchivePermission')) ?></p>
                        <?php elseif ($patientStatus === 'active'): ?>
                            <p><?= esc(lang('PatientRecovery.cannotArchiveLinked')) ?></p>
                        <?php else: ?>
                            <p><?= esc(lang('PatientRecovery.statusNotArchivable')) ?></p>
                        <?php endif ?>
                    <?php endif ?>
                </details>
            <?php endif ?>
        </aside>
    </div>
</div>
