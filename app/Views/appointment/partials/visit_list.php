<?php
$canEdit = $v4Can('appointments', 'edit');
$canView = $v4Can('appointments', 'view');
$canFindPatient = $v4Can('patients', 'view');
$listTitle = lang($recent ? 'Studio.recentMissed' : 'Studio.allVisits');
?>
<section class="form-section visit-registry">
    <?php if (!$appointments): ?>
        <p class="records-note"><?= esc(lang('Studio.emptyList')) ?></p>
    <?php else: ?>
        <div class="grid-scroll" tabindex="0" role="region" aria-label="<?= esc($listTitle, 'attr') ?>">
            <table data-stack-records class="studio-grid directory-table records-nav-table" data-grid-widths="25,13,14,16,12,20">
                <thead><tr>
                    <?php foreach (['name','time','type','resource','status','actions'] as $label): ?>
                        <th scope="col"><?= esc(lang('Studio.visit_'.$label)) ?></th>
                    <?php endforeach ?>
                </tr></thead>
                <tbody>
                <?php foreach ($appointments as $row): ?>
                    <?php
                    $visitId = (int) $row['id'];
                    $visitPath = 'appointment/'.$visitId;
                    $patientId = (int) ($row['patient_id'] ?? 0);
                    $name = trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? ''));
                    $date = formatDate($row['appointment_date']);
                    $time = formatTime($row['appointment_time']);
                    $stage = $stageLabels[$row['status']] ?? $row['status'];
                    $canRebook = $canBook && $canView && $patientId > 0 && in_array($row['status'], ['cancelled', 'no_show'], true);
                    $next = $recent && $canView && $patientId > 0 ? ($row['next_appointment'] ?? null) : null;
                    ?>
                    <tr>
                        <td>
                            <a class="directory-record-link" data-record-link href="<?= esc(workflow_context_url($visitPath, $listReturn), 'attr') ?>">
                                <strong id="visit-patient-<?= $visitId ?>"><?= esc($name) ?></strong>
                                <small><?= esc($row['appointment_id']) ?> · <?= esc(lang('Examination.view')) ?></small>
                                <?php if ($canRebook): ?>
                                    <small class="visit-rebook-context" aria-hidden="true">
                                        <bdi><?= esc($date.' · '.$time) ?></bdi> · <?= esc($stage) ?>
                                    </small>
                                <?php endif ?>
                            </a>
                            <?php if ($next): ?>
                                <span class="visit-next-booking" id="visit-next-<?= $visitId ?>">
                                    <?= esc(lang('UI.patientNextAppointment')) ?>
                                    <bdi dir="ltr"><?= esc(formatDate($next['appointment_date']).' · '.formatTime($next['appointment_time'])) ?></bdi>
                                </span>
                            <?php endif ?>
                            <?php if ($canRebook): ?>
                                <a class="button secondary visit-rebook"
                                   aria-describedby="visit-patient-<?= $visitId ?> visit-when-<?= $visitId ?> visit-stage-<?= $visitId ?><?= $next ? ' visit-next-'.$visitId : '' ?>"
                                   href="<?= esc(workflow_context_url($next ? 'appointment/create?patient_id='.$patientId.($canFindPatient ? '' : '&follow_up_visit='.$visitId) : 'appointment/create?rebook_from='.$visitId, $listReturn), 'attr') ?>">
                                    <?= $studioIcon('plus') ?><?= esc(lang($next ? 'Studio.bookAnother' : 'AppointmentRebooking.title')) ?>
                                </a>
                            <?php endif ?>
                        </td>
                        <td id="visit-when-<?= $visitId ?>"><?= esc($date) ?> <small><?= esc($time) ?></small></td>
                        <td><?= esc(lang('Studio.type_'.$row['appointment_type'])) ?></td>
                        <td>
                            <?= esc(!empty($row['provider_user_id']) ? \App\Libraries\ProviderDisplayLabel::forOption($row['provider_user_id'], $row['chair_name'] ?? '') : ($row['chair_name'] ?? '—')) ?>
                            <?php if ($roomLabel = \App\Libraries\AppointmentRoomLabel::forAppointment($row)): ?>
                                <small><?= esc(lang('ClinicRooms.required')) ?>: <?= esc($roomLabel) ?></small>
                            <?php endif ?>
                        </td>
                        <td id="visit-stage-<?= $visitId ?>"><span class="directory-status"><?= esc($stage) ?></span></td>
                        <td>
                            <div class="care-actions">
                                <?php if ($canEdit): ?>
                                    <a class="button secondary" href="<?= esc(workflow_context_url($visitPath.'/edit', $listReturn), 'attr') ?>">
                                        <?= $studioIcon('edit') ?><?= esc(lang('UserRole.edit')) ?>
                                    </a>
                                <?php endif ?>
                                <?php if ($canView): ?><?= view('components/clinical_print', ['printPath'=>$visitPath]) ?><?php endif ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
    <footer class="records-actions visit-pagination">
        <?php if ($page > 1): ?><a class="button secondary" href="<?= esc($filterUrl(['page'=>$page-1]), 'attr') ?>"><?= esc(lang('Studio.previous')) ?></a><?php endif ?>
        <span><?= esc(lang('Studio.pageNumber', ['page'=>$page])) ?></span>
        <?php if ($hasMore): ?><a class="button secondary" href="<?= esc($filterUrl(['page'=>$page+1]), 'attr') ?>"><?= esc(lang('Studio.next')) ?></a><?php endif ?>
    </footer>
</section>
