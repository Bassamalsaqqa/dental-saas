<?php
$label = static fn(string $key) => esc(lang('Studio.wa_practice_' . $key));
$stage = $practice['stage'];
$ar = $practice['language'] === 'ar';
?>
<section class="form-section" aria-labelledby="wa-practice">
    <h2 id="wa-practice" tabindex="-1"><?= $label('title') ?></h2>
    <p><?= $label('scope') ?></p>
    <?php if ($practice['masked'] !== ''): ?>
        <p><?= $label('sender') ?> <bdi dir="ltr"><?= esc($practice['masked']) ?></bdi></p>
    <?php endif ?>
    <p role="status"><?= $label('stage_' . $stage) ?></p>
    <form action="<?= base_url('settings/rehearsePatientWhatsApp') ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="rendered_clinic_id" value="<?= (int) $clinic ?>">
        <input type="hidden" name="revision" value="<?= (int) $practice['revision'] ?>">
        <?php if ($stage === 'connected'): ?>
            <div class="form-field">
                <label for="wa-purpose"><?= $label('purpose') ?></label>
                <select id="wa-purpose" name="purpose">
                    <?php foreach (\App\Services\PatientWhatsAppSimulation::PURPOSES as $purpose): ?>
                        <option value="<?= esc($purpose, 'attr') ?>" <?= $purpose === $practice['purpose'] ? 'selected' : '' ?>>
                            <?= esc(lang('Studio.workflow_' . $purpose)) ?>
                        </option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field">
                <label for="wa-language"><?= $label('language') ?></label>
                <select id="wa-language" name="language">
                    <option value="ar" lang="ar" <?= $ar ? 'selected' : '' ?>>العربية</option>
                    <option value="en" lang="en" <?= !$ar ? 'selected' : '' ?>>English</option>
                </select>
            </div>
        <?php endif ?>
        <?php if (in_array($stage, ['review', 'queued'], true)): ?>
            <p><?= esc(lang('Studio.workflow_' . $practice['purpose'])) ?> · <?= $label('permission') ?> <bdi dir="ltr">•••• 0001</bdi></p>
            <blockquote lang="<?= $ar ? 'ar' : 'en' ?>" dir="<?= $ar ? 'rtl' : 'ltr' ?>">
                <?= esc(lang('Studio.wa_practice_copy', [], $practice['language'])) ?>
            </blockquote>
        <?php endif ?>
        <div class="settings-actions">
            <?php foreach ($practice['actions'] as $button): ?>
                <button class="button <?= in_array($button, ['connect','choose','send','permit'], true) ? 'primary' : 'secondary' ?>"
                        name="action" value="<?= esc($button, 'attr') ?>"><?= $label($button) ?></button>
            <?php endforeach ?>
        </div>
    </form>
</section>
