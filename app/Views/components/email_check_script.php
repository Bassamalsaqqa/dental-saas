<?php
helper('asset');
$words = [
    'invalid'=>lang('Studio.checkEmailAddress'),
    'checking'=>lang('Studio.emailSearching'),
    'failed'=>lang('Studio.emailLookupFailed'),
    'available'=>lang('Studio.emailAvailable'),
    'existing'=>lang('Studio.emailExistingUser'),
    'restricted'=>lang('UserRole.existingAccountRestricted'),
    'already'=>lang('Studio.emailAlreadyMember'),
];
// The renderer can retain optional values between views. Bind onboarding copy to its explicit endpoint.
$emailCheckUrl ??= base_url('users/check-email');
if ($emailCheckUrl === base_url('controlplane/onboarding/check-email')) {
    $words += [
        'memberships'=>lang('Studio.emailMemberships'),
        'link'=>lang('Studio.emailWillLink'),
        'profile'=>lang('Studio.emailExistingAdmin'),
        'unknownClinic'=>lang('Studio.emailUnknownClinic'),
        'SUPERADMIN_FORBIDDEN'=>lang('UI.onboardingSuperadminForbidden'),
        'USER_INACTIVE'=>lang('UI.onboardingUserInactive'),
    ];
}
?>
<script src="<?= base_url('assets/js/studio-email-check.js') ?>?v=<?= esc(asset_version('assets/js/studio-email-check.js')) ?>"
        data-endpoint="<?= esc($emailCheckUrl, 'attr') ?>"
        data-labels="<?= esc(json_encode($words, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'attr') ?>" defer></script>
