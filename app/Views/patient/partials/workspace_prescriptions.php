<?php
use App\Services\PrescriptionMedicines;

if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}

$rxBack = $patientContextReturnTo . '?tab=prescriptions';
$canReadRx = $v4Can('prescriptions', 'view');
$canCreateRx = $v4Can('prescriptions', 'create');
?>
<div id="prescriptions-content" class="tab-content hidden">
    <section class="patient-tab-ambient">
        <header class="patient-section-header">
            <h3><?= esc(lang('UI.patientPrescriptions')) ?> <bdi>(<?= count($prescriptions) ?>)</bdi></h3>
            <?php if ($canCreateRx): ?>
                <a class="button primary" href="<?= esc(workflow_context_url('prescription/create?patient_id=' . (int) $patient['id'], $rxBack), 'attr') ?>">
                    <?= esc(lang('UI.patientCreatePrescription')) ?>
                </a>
            <?php endif ?>
        </header>
        <?php if (!$prescriptions): ?>
            <p class="patient-empty"><?= esc(lang('UI.patientNoPrescriptions')) ?></p>
        <?php else: ?>
            <table class="patient-record-table studio-grid" data-record-type="prescriptions"
                   data-grid-widths="<?= $canReadRx ? '15,21,14,14,13,12,11' : '15,24,17,16,15,13' ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
                <thead>
                    <tr>
                        <?php foreach (['prescribed_date','medicine_name','dosage','frequency','duration','status'] as $field): ?>
                            <th scope="col"><?= esc(lang('Prescription.' . $field)) ?></th>
                        <?php endforeach ?>
                        <?php if ($canReadRx): ?><th scope="col" data-action-column><?= esc(lang('UI.patientActions')) ?></th><?php endif ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($prescriptions as $rxRecord):
                        $rxDate = substr((string) ($rxRecord['prescribed_date'] ?? ''), 0, 10);
                        $rxUrl = $canReadRx ? workflow_context_url('prescription/' . (int) $rxRecord['id'], $rxBack) : null;
                        $rxRef = $rxRecord['prescription_id'] ?? ('RX-' . str_pad($rxRecord['id'], 6, '0', STR_PAD_LEFT));
                        $rxMedicines = PrescriptionMedicines::rows($rxRecord);
                        // Keep each saved medicine, dose and schedule together, even in an incomplete older record.
                        foreach ($rxMedicines ?: [[]] as $rxMedicine): ?>
                        <tr class="patient-record-row" data-date="<?= esc($rxDate, 'attr') ?>"
                            <?php if ($rxUrl): ?>data-href="<?= esc($rxUrl, 'attr') ?>"<?php endif ?>>
                            <td>
                                <bdi dir="ltr"><?= $rxDate !== '' ? esc(formatDate($rxDate)) : '—' ?></bdi>
                                <small><bdi><?= esc($rxRef) ?></bdi></small>
                            </td>
                            <td>
                                <strong class="patient-record-title"><bdi><?= $rxMedicines
                                    ? esc(PrescriptionMedicines::display($rxMedicine, 'name'))
                                    : esc(lang('Prescription.no_medication_information_available')) ?></bdi></strong>
                            </td>
                            <?php foreach (['dosage','frequency','duration'] as $rxField): ?>
                                <td><bdi><?= esc(PrescriptionMedicines::display($rxMedicine, $rxField)) ?></bdi></td>
                            <?php endforeach ?>
                            <td><?= esc(PrescriptionMedicines::status($rxRecord)) ?></td>
                            <?php if ($rxUrl): ?>
                                <td>
                                    <a href="<?= esc($rxUrl, 'attr') ?>" class="patient-table-action">
                                        <?= esc(lang('UI.patientView')) ?><span class="sr-only"> <?= esc($rxRef) ?></span>
                                    </a>
                                </td>
                            <?php endif ?>
                        </tr>
                        <?php endforeach ?>
                    <?php endforeach ?>
                </tbody>
            </table>
            <p class="patient-empty patient-filter-empty" role="status" hidden><?= esc(lang('Studio.noMatchingRecords')) ?></p>
        <?php endif ?>
    </section>
</div>
