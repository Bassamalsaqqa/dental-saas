<?php helper('asset'); ?>
<script src="<?= base_url('assets/js/studio-patient-context.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-context.js')) ?>" defer></script>
<?php if (empty($contextOnly)): ?>
<script src="<?= base_url('assets/js/studio-patient-intake.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-intake.js')) ?>" defer></script>
<?php endif ?>
