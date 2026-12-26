<header class="patient-identity" data-patient-context-url="<?= esc(base_url('patient'), 'attr') ?>">
    <div class="patient-identity-name">
        <span class="patient-identity-avatar" aria-hidden="true"><?= esc(ui_initials($patient['first_name'] ?? '', $patient['last_name'] ?? '', 'P')) ?></span>
        <div>
            <h1 dir="auto"><?= esc($fullName) ?></h1>
            <p>
                <span><?= esc(lang('UI.patientPatientId')) ?> <bdi dir="ltr"><?= esc($patient['patient_id'] ?? '') ?></bdi></span>
                <span class="patient-identity-status"><?= esc($patientStatusLabel) ?></span>
            </p>
        </div>
    </div>
    <div class="patient-identity-contact">
        <?php $details = array_filter([$patientGenderLabel, $patientAgeLabel, trim($patient['city'] ?? '')]); ?>
        <?php if ($details): ?><p><?php foreach ($details as $detail): ?><bdi><?= esc($detail) ?></bdi><?php endforeach ?></p><?php endif ?>
        <p>
            <?php if (!empty($patient['phone'])): ?>
                <a dir="ltr" href="tel:<?= esc(preg_replace('/[^+0-9]/', '', $patientPhone), 'attr') ?>"><?= esc($patientPhone) ?></a>
            <?php else: ?>
                <span><?= esc($patientPhone) ?></span>
            <?php endif ?>
            <strong data-wa-stopped<?= empty($patient_whatsapp_optout) ? ' hidden' : '' ?>><?= esc(lang('UI.patientWhatsAppOptedOut')) ?></strong>
        </p>
    </div>
    <dl class="patient-identity-facts">
        <div>
            <dt><?= esc($nextVisitHeading) ?></dt>
            <dd>
                <?php if (!empty($nextAppointment['id']) && $v4Can('appointments', 'view')): ?>
                    <a href="<?= esc(workflow_context_url('appointment/' . (int) $nextAppointment['id'], $patientContextReturnTo), 'attr') ?>"><bdi dir="ltr"><?= esc($nextAppointmentLabel) ?></bdi></a>
                <?php else: ?>
                    <bdi><?= esc($nextAppointmentLabel) ?></bdi>
                <?php endif ?>
            </dd>
        </div>
        <?php if ($canViewFinance): ?>
            <div>
                <dt id="snapshot-card-label-finances"><?= esc(lang('Finance.openInvoices')) ?></dt>
                <dd>
                    <button type="button" data-patient-tab="finances" class="button secondary" id="snapshot-card-val-finances"
                            aria-labelledby="snapshot-card-label-finances snapshot-card-val-finances" aria-controls="finances-content"
                            title="<?= esc(lang('Finance.accountStatements'), 'attr') ?>"><bdi><?= $openInvoicesCount === null ? esc(lang('UI.patientReviewInvoices')) : (int) $openInvoicesCount ?></bdi></button>
                </dd>
            </div>
        <?php endif ?>
    </dl>
    <div class="patient-identity-actions">
        <?php if ($v4Can('patients', 'edit')): ?>
            <button type="button" class="button secondary" data-dialog="patient-whatsapp" aria-haspopup="dialog">
                <?= esc(lang('UI.patientWaNumber')) ?>
            </button>
            <button type="button" class="button secondary" data-app-drawer-open="patientProfileEditDrawer"><?= esc(lang('UI.patientEditPatient')) ?></button>
        <?php endif ?>
        <a class="button secondary" href="<?= esc(workflow_back('patients', $return_to ?? null), 'attr') ?>"><?= esc(lang('UI.back')) ?></a>
    </div>
</header>

<?php if ($hasStructuredMedicalAlerts): ?>
    <section class="patient-alert-banner" aria-labelledby="patient-alert-title">
        <div>
            <h2 id="patient-alert-title"><?= esc(lang('UI.patientMedicalAlertsSummary')) ?> (<?= $medicalAlertCount ?>)</h2>
            <ul>
                <?php foreach ($activeMedicalAlerts as $alert): ?>
                    <li><?= esc($alert['label']) ?></li>
                <?php endforeach ?>
            </ul>
        </div>
        <button type="button" class="button secondary" data-patient-tab="details" data-patient-focus="patient-medical-details">
            <?= esc(lang('UI.patientReviewMedicalDetails')) ?>
        </button>
    </section>
<?php endif ?>
<p class="medical-assessment-note" role="note"><?= esc(lang('Studio.medicalAssessmentNotice')) ?></p>
