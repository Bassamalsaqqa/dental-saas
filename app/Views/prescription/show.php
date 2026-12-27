<?php
use App\Services\PrescriptionMedicines;

helper('asset');
include APPPATH . 'Views/layouts/partials/view_permissions.php';
include APPPATH . 'Views/layouts/partials/studio_icons.php';

$tr = static fn(string $key) => esc(lang('Prescription.' . $key));
$row = $prescription;
$patientName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
$creator = trim(($row['creator_first_name'] ?? '') . ' ' . ($row['creator_last_name'] ?? ''));
$medicines = PrescriptionMedicines::rows($row);
$code = trim((string) ($row['patient_number'] ?? ''));
$reference = $row['prescription_id'] ?? ('RX-' . str_pad($row['id'], 6, '0', STR_PAD_LEFT));
$path = 'prescription/' . (int) $row['id'];
$canDelete = empty($hasFiles) && $v4Can('prescriptions','delete');
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['forms','directory','records','care'] as $style): ?>
    <?php $asset = 'assets/css/studio-' . $style . '.css'; ?>
    <link rel="stylesheet" href="<?= base_url($asset) ?>?v=<?= esc(asset_version($asset)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="record-workspace rx-workspace">
    <header class="record-heading">
        <div>
            <h1><?= $tr('details_title') ?> <bdi><?= esc($reference) ?></bdi></h1>
            <p>
                <bdi><?= esc($patientName) ?></bdi>
                <?php if ($code !== ''): ?> · <?= $tr('patient_id') ?> <bdi><?= esc($code) ?></bdi><?php endif ?>
            </p>
        </div>
        <nav class="care-actions">
            <a class="button secondary" href="<?= esc(workflow_back('prescriptions', $return_to ?? null), 'attr') ?>"><?= esc(lang('Studio.back')) ?></a>
            <?php if ($v4Can('prescriptions','print')): ?>
                <?= view('components/clinical_print', ['printPath'=>$path]) ?>
            <?php endif ?>
            <?php if ($v4Can('prescriptions','edit')): ?>
                <a class="button primary" href="<?= esc(workflow_context_url($path . '/edit', $return_to ?? null), 'attr') ?>">
                    <?= $tr('edit_prescription') ?>
                </a>
            <?php endif ?>
        </nav>
    </header>
    <?php if (!empty($hasFiles)): ?>
        <p class="form-notice"><?= esc(lang('ClinicalReview.linked')) ?></p>
    <?php endif ?>
    <section class="record-panel">
        <dl class="record-rx-context">
            <?php foreach (['prescribed_date','expiry_date'] as $key): ?>
                <div>
                    <dt><?= $tr($key) ?></dt>
                    <dd><bdi dir="ltr"><?= !empty($row[$key]) ? esc(formatDate($row[$key])) : '—' ?></bdi></dd>
                </div>
            <?php endforeach ?>
            <div><dt><?= $tr('status') ?></dt><dd><?= esc(PrescriptionMedicines::status($row)) ?></dd></div>
        </dl>
    </section>
    <div class="record-layout record-layout--rx">
        <section class="record-panel">
            <h2><?= $tr('medicines') ?></h2>
            <div class="record-medicines">
                <?php foreach ($medicines as $medicine): ?>
                    <article>
                        <h3><bdi><?= esc(PrescriptionMedicines::display($medicine, 'name')) ?></bdi></h3>
                        <dl>
                            <?php foreach (['dosage','frequency','duration'] as $key): ?>
                                <div>
                                    <dt><?= $tr($key) ?></dt>
                                    <dd><bdi><?= esc(PrescriptionMedicines::display($medicine, $key)) ?></bdi></dd>
                                </div>
                            <?php endforeach ?>
                        </dl>
                    </article>
                <?php endforeach ?>
                <?php if (!$medicines): ?><p><?= $tr('no_medication_information_available') ?></p><?php endif ?>
            </div>
        </section>
        <aside>
            <section class="record-panel">
                <h2><?= $tr('instructions') ?></h2>
                <p class="care-preserve-lines" dir="auto"><?= trim((string) ($row['instructions'] ?? '')) !== ''
                    ? esc($row['instructions']) : $tr('no_instructions_provided') ?></p>
            </section>
            <section class="record-panel">
                <h2><?= esc(lang('Studio.patientIdentity')) ?></h2>
                <?php if ($v4Can('patients','view')): ?>
                    <a class="button secondary" href="<?= base_url('patient/' . (int) $row['patient_id'] . '?tab=prescriptions') ?>">
                        <bdi><?= esc($patientName) ?></bdi>
                    </a>
                <?php else: ?>
                    <p><bdi><?= esc($patientName) ?></bdi></p>
                <?php endif ?>
                <?php if (!empty($row['phone'])): ?>
                    <p><a href="tel:<?= esc($row['phone'], 'attr') ?>"><bdi dir="ltr"><?= esc($row['phone']) ?></bdi></a></p>
                <?php endif ?>
                <?php if (!empty($row['treating_name_snapshot'])): ?>
                    <p><?= esc(lang('DoctorScheduleSettings.treating')) ?> · <bdi><?= esc($row['treating_name_snapshot']) ?></bdi></p>
                <?php endif ?>
                <?php if ($creator !== ''): ?><p><?= esc(lang('Studio.createdBy')) ?> · <bdi><?= esc($creator) ?></bdi></p><?php endif ?>
                <?php if (!empty($row['created_at'])): ?><small><bdi><?= esc(formatDateTime($row['created_at'])) ?></bdi></small><?php endif ?>
            </section>
            <?php if ($canDelete): ?>
                <button class="button destructive" type="button" data-dialog="rx-delete-dialog"><?= $tr('delete_prescription') ?></button>
            <?php endif ?>
        </aside>
    </div>
    <?php if ($canDelete): ?>
        <?= view('components/record_action_dialog', ['studioIcon' => $studioIcon, 'command' => [
            'id' => 'rx-delete', 'revision' => $command_revision ?? null, 'method' => 'DELETE',
            'url' => base_url($path), 'return' => workflow_back('prescriptions', $return_to ?? null),
            'identity' => [$patientName, $code, $reference],
            'prompt' => lang('Prescription.delete_confirm_hard'),
            'label' => lang('Prescription.delete_prescription'),
            'failed' => lang('Prescription.delete_error_occurred'),
        ]]) ?>
    <?php endif ?>
<?php if (!empty($versions)): ?><?= view('components/clinical_versions', ['versions'=>$versions, 'return_to'=>$return_to ?? null]) ?><?php endif ?>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if ($canDelete): ?>
    <script src="<?= base_url('assets/js/studio-record-actions.js') ?>?v=<?= esc(asset_version('assets/js/studio-record-actions.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
