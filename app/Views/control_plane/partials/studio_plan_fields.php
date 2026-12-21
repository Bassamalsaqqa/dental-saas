<?php
use App\Services\PlatformPlanEditor;

$plan = $plan ?? null;
$editor = $planEditor ?? PlatformPlanEditor::form($plan);
$values = $editor['values'];
$errors = $planErrors ?? [];
$label = static fn(string $key) => esc(lang('Studio.' . $key));
$invalid = static function (string $field) use ($errors): string {
    return isset($errors['plan-' . $field]) ? 'aria-invalid="true" aria-describedby="plan-' . $field . '-error"' : '';
};
$feedback = static function (string $field) use ($errors): void {
    if (isset($errors['plan-' . $field])): ?>
        <p class="field-error" id="plan-<?= $field ?>-error"><?= esc($errors['plan-' . $field]) ?></p>
    <?php endif;
};
?>
<?php if ($plan): ?>
    <input type="hidden" name="plan_revision" value="<?= PlatformPlanEditor::revision($plan) ?>">
<?php endif ?>
<section class="form-section">
    <header><h2><?= $label('planIdentity') ?></h2></header>
    <div class="platform-plan-identity">
        <div class="form-field">
            <label for="plan-name"><?= $label('planName') ?></label>
            <input id="plan-name" name="name" type="text" dir="auto" value="<?= esc($values['name'], 'attr') ?>"
                   maxlength="100" required <?= $invalid('name') ?>>
            <?php $feedback('name') ?>
        </div>
        <div class="form-field">
            <label for="plan-price"><?= $label('planPrice') ?> ($)</label>
            <input id="plan-price" name="price" type="text" inputmode="decimal" dir="ltr"
                   value="<?= esc($values['price'], 'attr') ?>" <?= $invalid('price') ?>>
            <?php $feedback('price') ?>
        </div>
        <div class="form-field">
            <label for="plan-duration"><?= $label('planDuration') ?></label>
            <select id="plan-duration" name="duration" <?= $invalid('duration') ?>>
                <?php if (!in_array($values['duration'], PlatformPlanEditor::TERMS, true)): ?>
                    <option value="<?= esc($values['duration'], 'attr') ?>" selected><?= esc($values['duration'] ?: lang('Studio.planNotSet')) ?></option>
                <?php endif ?>
                <?php foreach (PlatformPlanEditor::TERMS as $duration): ?>
                    <option value="<?= $duration ?>" <?= $values['duration'] === $duration ? 'selected' : '' ?>><?= $label($duration) ?></option>
                <?php endforeach ?>
            </select>
            <?php $feedback('duration') ?>
        </div>
        <div class="form-field">
            <label for="plan-status"><?= esc(lang('UserRole.status')) ?></label>
            <select id="plan-status" name="status" <?= $invalid('status') ?>>
                <?php if (!in_array($values['status'], ['active','inactive'], true)): ?>
                    <option value="" selected><?= $label('planNotSet') ?></option>
                <?php endif ?>
                <?php foreach (['active','inactive'] as $status): ?>
                    <option value="<?= $status ?>" <?= $values['status'] === $status ? 'selected' : '' ?>><?= esc(lang('UserRole.' . $status)) ?></option>
                <?php endforeach ?>
            </select>
            <?php $feedback('status') ?>
        </div>
    </div>
    <div class="form-field role-description">
        <label for="plan-description"><?= $label('planDescription') ?></label>
        <textarea id="plan-description" name="description" rows="2" dir="auto" <?= $invalid('description') ?>><?= esc($values['description']) ?></textarea>
        <?php $feedback('description') ?>
    </div>
</section>
<section class="form-section">
    <header>
        <h2><?= $label('planLimits') ?></h2>
        <p><?= $label('planUnlimited') ?><?= $plan ? ' ' . $label('planMissingLimits') : '' ?></p>
    </header>
    <div class="platform-plan-limits">
        <?php foreach (PlatformPlanEditor::LIMITS as $field=>[, $title]): ?>
            <div class="form-field">
                <label for="plan-<?= $field ?>"><?= $label($title) ?></label>
                <input id="plan-<?= $field ?>" name="<?= $field ?>" type="text" dir="ltr" <?= $invalid($field) ?>
                       <?= $field === 'trial_days' ? 'inputmode="numeric"' : '' ?>
                       value="<?= esc($values[$field], 'attr') ?>" placeholder="<?= $label('planNotSet') ?>">
                <?php if ($field === 'storage_gb'): ?>
                    <small><?= $label('planZeroStorage') ?></small>
                <?php elseif ($field === 'attachments_max_file_mb'): ?>
                    <small><?= $label('planZeroFile') ?></small>
                <?php elseif ($field === 'user_seats' && is_numeric($values[$field])
                    && (float) $values[$field] < 0 && (string) $values[$field] !== '-1'): ?>
                    <small><?= $label('planSeatLegacy') ?></small>
                <?php endif ?>
                <?php $feedback($field) ?>
            </div>
        <?php endforeach ?>
    </div>
</section>
<section class="form-section">
    <header>
        <h2><?= $label('planFeatures') ?></h2>
        <p><?= $label('planExplicitFeatures') ?></p>
    </header>
    <div class="permission-grid">
        <?php foreach ($editor['flags'] as $key=>$flag): ?>
            <label class="permission-choice">
                <input type="hidden" name="<?= $flag['name'] ?>" value="0">
                <input id="plan-<?= $key ?>" type="checkbox" name="<?= $flag['name'] ?>" value="1"
                       <?= $flag['checked'] ? 'checked' : '' ?> <?= $invalid($key) ?>>
                <span>
                    <strong><?= $label('planFeature_' . $key) ?></strong>
                    <?php if ($key === 'whatsapp'): $allowance = $editor['whatsappLimit']; ?>
                        <small>
                            <?= $label('planWaAllowance') ?> ·
                            <?= $allowance === null ? $label('planNotSet') : ($allowance === -1 ? $label('unlimited') : $allowance) ?>
                            <?php if (!$allowance || $allowance < -1): ?> · <?= $label('planWaNoAllowance') ?><?php endif ?>
                        </small>
                    <?php endif ?>
                    <?php $feedback($key) ?>
                </span>
            </label>
        <?php endforeach ?>
    </div>
</section>
