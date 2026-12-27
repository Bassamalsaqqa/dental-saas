<?php if (isset($creditLimit)): ?><p><?= esc($tr('creditLimit')) ?> <bdi dir="ltr"><?= esc($creditLimit) ?></bdi></p><?php endif ?>
<?php if (empty($targets)): ?><p><?= esc($tr('noTarget')) ?></p><?php endif ?>
<p><a href="<?= esc(site_url('finance/create?patient_id=' . (int) $invoice['patient_id']), 'attr') ?>"><?= esc($tr('createReplacement')) ?></a></p>
<?php if (!empty($targets)): ?>
<form class="ic-card" method="post" action="<?= esc(site_url('finance/' . $invoiceId . '/corrections/link-replacement'), 'attr') ?>">
<?php if (isset($resumeCredit)): ?><input type="hidden" name="resume_credit" value="<?= (int)$resumeCredit ?>"><?php endif ?>
<?= csrf_field() ?><?= view('components/studio_context') ?><p class="ic-help"><?= esc($tr('replacementHelp')) ?></p>
<?php require __DIR__.'/replacement_picker.php' ?>
<label class="ic-check"><input type="checkbox" name="confirm" value="1" required><span><?= esc($tr('linkConfirm')) ?></span></label>
<button class="ic-button" type="submit"><?= esc($tr('linkAction')) ?></button>
</form><?php endif ?>
