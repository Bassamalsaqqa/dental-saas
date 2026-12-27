<?php
if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}
$canOpenAppointment = $v4Can('appointments', 'view');
?>
<div id="appointments-content" class="tab-content<?= ($workspace_history['query']['tab'] ?? '') === 'appointments' ? '' : ' hidden' ?>">
                            <?= view('patient/partials/history_navigation', ['history_page' => $workspaceHistoryPages['appointments'] ?? null, 'history_navigation' => $historyNavigation['appointments'] ?? null]) ?>
                            <section class="patient-tab-ambient">
        <header class="patient-section-header">
            <h3><?= esc(lang('UI.patientAppointments')) ?> <span><?= (int) ($historyCounts['appointments'] ?? count($appointments)) ?></span></h3>
            <?php if ($v4Can('appointments', 'create')): ?>
                <button type="button" data-app-drawer-open="patientAppointmentDrawer" class="button primary patient-appointment-create-action">
                    <?= esc(lang('UI.patientScheduleAppointment')) ?>
                </button>
            <?php endif ?>
        </header>
        <?php if (!empty($appointments)): ?>
            <table class="patient-record-table studio-grid" data-record-type="appointments" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
                <thead>
                    <tr>
                        <th scope="col"><?= esc(lang('UI.patientDateTime')) ?></th>
                        <th scope="col"><?= esc(lang('UI.patientType')) ?></th>
                        <th scope="col"><?= esc(lang('UI.patientDuration')) ?></th>
                        <th scope="col"><?= esc(lang('UI.patientStatus')) ?></th>
                        <th scope="col"><?= esc(lang('UI.patientActions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($appointments as $apt): ?>
                        <?php
                        $appointmentDateKey = !empty($apt['appointment_date']) ? substr((string) $apt['appointment_date'], 0, 10) : '';
                        $appointmentClinical = $appointmentDateKey !== '' ? ($sameDayClinicalByDate[$appointmentDateKey] ?? null) : null;
                        $appointmentClinicalCount = !empty($appointmentClinical)
                            ? (int) ($appointmentClinical['examination_count'] ?? count($appointmentClinical['examinations'] ?? [])) + (int) ($appointmentClinical['treatment_count'] ?? count($appointmentClinical['treatments'] ?? []))
                            : 0;
                        $appointmentStatusKey = strtolower((string) ($apt['status'] ?? ''));
                        $appointmentStatusLabel = \App\Services\PatientWorkspaceTimelinePresenter::displayStatus([
                            'type' => 'appointment', 'status' => $appointmentStatusKey,
                            'status_label' => $appointmentStatusKey ?: lang('UI.patientUnknown'),
                        ]);
                        $appointmentTypeLabel = \App\Libraries\AppointmentLabels::type((string) ($apt['appointment_type'] ?? ''));
                        $doctorId = (int) ($apt['provider_user_id'] ?? 0);
                        $snapshot = trim((string) ($apt['chair_name'] ?? ''));
                        $doctorLabel = $doctorId > 0
                            ? \App\Libraries\ProviderDisplayLabel::forOption($doctorId, $snapshot)
                            : ($snapshot === '' ? lang('DoctorScheduling.unassignedDoctor')
                                : \App\Libraries\ProviderDisplayLabel::forUnassignedOption($snapshot));
                        $appointmentReturn = $historyNavigation['appointments']['return'] ?? $patientContextReturnTo;
                        $appointmentUrl = workflow_context_url('appointment/' . $apt['id'], $appointmentReturn);
                        ?>
                        <tr class="patient-record-row" <?php if ($canOpenAppointment): ?>data-href="<?= esc($appointmentUrl) ?>"<?php endif ?> data-date="<?= esc($appointmentDateKey, 'attr') ?>">
                            <td>
                                <div><?= esc(formatDate($apt['appointment_date'])) ?></div>
                                <div><?= esc(lang('UI.patientAt')) ?> <?= esc(formatTime($apt['appointment_time'])) ?></div>
                            </td>
                            <td>
                                <div class="patient-record-title"><?= esc($appointmentTypeLabel) ?></div>
                                <div>
                                    <bdi><?= esc($doctorLabel) ?></bdi>
                                    <?php if ($roomLabel = \App\Libraries\AppointmentRoomLabel::forAppointment($apt)): ?><div><?= esc(lang('ClinicRooms.required')) ?>: <?= esc($roomLabel) ?></div><?php endif; ?>
                                </div>
                                <?php if ($appointmentClinicalCount > 0): ?>
                                    <div>
                                        <span><?= esc(lang('UI.patientSameDayClinicalWork')) ?> · <?= $appointmentClinicalCount ?></span>
                                        <?php foreach (['examinations'=>'examination', 'treatments'=>'treatment'] as $module=>$path):
                                            $clinicalItem = array_slice($appointmentClinical[$module] ?? [], 0, 1)[0] ?? null;
                                            if (!$clinicalItem) continue; ?>
                                            <?php if ($v4Can($module, 'view')): ?>
                                                <a href="<?= esc(workflow_context_url($path.'/'.(int) $clinicalItem['id'], $appointmentReturn)) ?>">
                                                    <bdi><?= esc($clinicalItem['label']) ?></bdi>
                                                </a>
                                            <?php else: ?>
                                                <bdi><?= esc($clinicalItem['label']) ?></bdi>
                                            <?php endif ?>
                                        <?php endforeach ?>
                                    </div>
                                <?php endif ?>
                            </td>
                            <td><?= isset($apt['duration']) ? esc($apt['duration']).' '.esc(lang('UI.patientMinutes')) : '—' ?></td>
                            <td><?= esc($appointmentStatusLabel) ?></td>
                            <td>
                                <?php if ($canOpenAppointment): ?><a href="<?= esc($appointmentUrl) ?>" class="patient-table-action"><?= esc(lang('UI.patientView')) ?></a><?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="patient-empty"><?= esc(lang(isset($workspace_history) ? 'PatientHistory.none' : 'UI.patientNoAppointments')) ?></p>
        <?php endif ?>
    </section>
</div>
