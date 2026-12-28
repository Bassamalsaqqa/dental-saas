<?php
// Callers own permission, self and login checks. The identity must match the requested member.
$memberId = (int) $member->id;
$memberName = trim(($member->first_name ?? '') . ' ' . ($member->last_name ?? ''));
$identifier = trim((string) ($member->email ?? '')) ?: '#' . $memberId;
$remove = $change === 'remove';
$returnDoctor = !$remove && !empty($returnToRoster);
[$label, $prompt] = match (true) {
    $remove => ['UserRole.removeClinicAccess', 'UserRole.confirmRemoveClinicAccess'],
    $returnDoctor => ['UserRole.returnDoctor', 'UserRole.rosterReturn'],
    $change === 'deactivate' => ['Studio.deactivateMembership', 'UserRole.confirmDeactivateMembership'],
    default => ['Studio.activateMembership', 'UserRole.confirmActivateMembership'],
};
?>
<button type="button" class="button <?= $remove ? 'destructive' : 'secondary' ?>"
        data-management-action data-method="<?= $remove ? 'DELETE' : 'POST' ?>"
        data-url="<?= esc(base_url('users/'.$memberId.($remove ? '' : '/toggle-status')), 'attr') ?>"
        data-record-revision="<?= esc($change === 'activate' ? ($member->activation_revision ?? '') : ($member->membership_revision ?? ''), 'attr') ?>"
        data-member-name="<?= esc($memberName ?: lang('UserRole.user'), 'attr') ?>"
        data-member-identifier="<?= esc($identifier, 'attr') ?>"
        <?php if (($remove || $change === 'deactivate') && !empty($memberReview)): ?>
            data-member-review="<?= esc($memberReview, 'attr') ?>"
        <?php endif ?>
        data-confirm="<?= esc(lang($prompt), 'attr') ?>"
        <?php if (!$remove): ?>
            data-status="<?= $change === 'activate' ? 1 : 0 ?>"
            <?= !empty($blocked) && !$returnDoctor ? 'disabled' : '' ?>
            <?= !empty($withPrerequisite) ? 'aria-describedby="login-prerequisite"' : '' ?>
        <?php endif ?>>
    <?= esc(lang($label)) ?>
</button>
