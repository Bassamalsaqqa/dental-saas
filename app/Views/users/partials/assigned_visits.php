<?php if (isset($assignedVisits) && !$assignedVisits): ?>
<p id="assigned-visits" tabindex="-1"><?= esc(lang('UserRole.noAssignedVisits')) ?></p>
<?php elseif (!empty($assignedVisits) || !empty($visitCheckFailed)): ?>
<section class="form-section" id="assigned-visits" tabindex="-1">
    <h2><?= esc(lang('UserRole.visitReview')) ?></h2>
    <?php if (!empty($visitCheckFailed)): ?>
        <p role="alert"><?= esc(lang('UserRole.visitCheckFailed')) ?></p>
    <?php else: ?>
        <p><?= esc(lang('UserRole.assignedVisits')) ?></p>
        <ul>
            <?php foreach (array_slice($assignedVisits, 0, 100) as $visit): ?>
                <li>
                    <a class="button secondary" href="<?= esc(workflow_context_url('appointment/'.(int)$visit['id']), 'attr') ?>">
                        <bdi dir="ltr">#<?= (int)$visit['id'] ?> · <?= esc($visit['appointment_date']) ?> <?= esc(substr($visit['appointment_time'], 0, 5)) ?></bdi>
                        <?= esc(lang(\App\Libraries\AppointmentLabels::stageKey($visit['status']) ?? 'Studio.unknown')) ?>
                    </a>
                </li>
            <?php endforeach ?>
        </ul>
        <?php if (count($assignedVisits) > 100): ?><p><?= esc(lang('UserRole.moreVisits')) ?></p><?php endif ?>
    <?php endif ?>
    <a class="button secondary" href="<?= esc($refreshVisits, 'attr') ?>"><?= esc(lang('UserRole.recheckVisits')) ?></a>
</section>
<?php endif ?>
