<?php
use App\Services\ContractPresentation;

if (!isset($v4Can)) {
    include APPPATH.'Views/layouts/partials/view_permissions.php';
}
$mayManagePlans = $v4Can('patients', 'edit');
$agreementReturn = 'patient/'.(int) $patient['id'].'?tab=contracts';
?>
<div id="contracts-content" class="tab-content<?= ($workspace_history['query']['tab'] ?? '') === 'contracts' ? '' : ' hidden' ?>">
    <section class="patient-tab-ambient">
        <header class="patient-section-header">
            <h3><?= esc(lang('UI.patientContractHistory')) ?></h3>
            <?php if ($mayManagePlans): ?>
                <a class="button primary" href="<?= esc(workflow_context_url('contracts/create/'.(int) $patient['id'], $agreementReturn), 'attr') ?>">
                    <?= esc(lang('UI.patientCreateTreatmentPlan')) ?>
                </a>
            <?php endif ?>
        </header>
        <?php if (empty($contracts)): ?>
            <p class="patient-empty"><?= esc(lang('UI.patientNoContractsYet')) ?></p>
        <?php else: ?>
            <table class="patient-record-table studio-grid" data-record-type="contracts"
                   data-grid-widths="21,17,12,18,32" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
                <thead><tr>
                    <?php foreach (['patientDate','patientStatus','patientExam','patientTotal','patientActions'] as $heading): ?>
                        <th scope="col"><?= esc(lang('UI.'.$heading)) ?></th>
                    <?php endforeach ?>
                </tr></thead>
                <tbody>
                    <?php foreach ($contracts as $contract):
                        $id = (int) $contract['id'];
                        $path = 'contracts/'.$id;
                        $agreementUrl = workflow_context_url($path, $agreementReturn);
                        $created = (string) ($contract['created_at'] ?? '');
                        $draft = ($contract['status'] ?? null) === 'draft';
                        $intact = $draft && !empty($contract['intact_draft']);
                    ?>
                        <tr class="patient-record-row" data-date="<?= esc(substr($created, 0, 10), 'attr') ?>" data-href="<?= esc($agreementUrl, 'attr') ?>">
                            <td><bdi>#<?= $id ?></bdi><br><bdi><?= $created !== '' ? esc(formatDateTime($created)) : '—' ?></bdi></td>
                            <td>
                                <span class="patient-record-status"><?= esc(ContractPresentation::status($contract)) ?></span>
                                <?php if ($draft && !$intact): ?><small><?= esc(lang('Studio.cbIncompleteRecord')) ?></small><?php endif ?>
                            </td>
                            <td><bdi><?= !empty($contract['examination_id']) ? '#'.(int) $contract['examination_id'] : '—' ?></bdi></td>
                            <td><bdi><?= esc(ContractPresentation::total($contract)) ?></bdi></td>
                            <td>
                                <div class="patient-table-actions">
                                    <a href="<?= esc($agreementUrl, 'attr') ?>" class="patient-table-action"><?= esc(lang('UI.patientView')) ?></a>
                                    <?php if ($mayManagePlans && $intact): ?>
                                        <a href="<?= esc(workflow_context_url($path.'/edit', $agreementReturn), 'attr') ?>"
                                           class="patient-table-action"><?= esc(lang('Studio.crEditDraft')) ?></a>
                                    <?php endif ?>
                                    <a href="<?= base_url('contracts/' . $contract['id'] . '/print') ?>"
                                       class="patient-table-action"><?= esc(lang('UI.patientPrint')) ?></a>
                                    <?php if ($mayManagePlans && $intact): ?>
                                        <a class="patient-table-action patient-table-action-danger"
                                           href="<?= esc(workflow_context_url($path.'?review=delete', $agreementReturn), 'attr') ?>">
                                            <?= esc(lang('Studio.removeDraft')) ?>
                                        </a>
                                    <?php endif ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
            <p class="patient-empty patient-filter-empty" role="status" hidden><?= esc(lang('Studio.noMatchingRecords')) ?></p>
        <?php endif ?>
    </section>
</div>
