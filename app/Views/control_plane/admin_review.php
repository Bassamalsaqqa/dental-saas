<script id="admin-review-config" type="application/json">
<?= json_encode([
    'account' => $reviewAccount ?? null,
    'fallback' => $reviewFallback ?? 0,
    'clinic' => lang('Studio.platformClinic'),
    'incoming' => lang('UI.clinicAdminTitle'),
    'outgoing' => lang('UI.currentAdministratorLabel'),
    'previous' => lang('Studio.platformPreviousAdminAction'),
    'reason' => lang('UI.clinicAdminReason'),
    'assign' => lang('UI.clinicAdminConfirmAssign'),
    'confirm' => lang('UI.adminReviewFallback'),
    'replace' => lang('UI.clinicAdminConfirmReplace'),
    'restore' => lang('UI.clinicAdminConfirmRestore'),
    'effect' => lang('UI.adminReviewEffect'),
    'promotion' => lang('UI.adminReviewAssign'),
    'repair' => lang('UI.clinicAdminRestoreHelp'),
    'demote_to_staff' => lang('UI.adminReviewDemote'),
    'keep_role' => lang('UI.adminReviewKeep'),
    'deactivate_membership' => lang('UI.adminReviewDeactivate'),
    'changed' => lang('UI.adminReviewChanged'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>
</script>
<script src="<?= base_url('assets/js/studio-admin-review.js') ?>?v=<?= esc(asset_version('assets/js/studio-admin-review.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-platform-confirm.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform-confirm.js')) ?>" defer></script>
