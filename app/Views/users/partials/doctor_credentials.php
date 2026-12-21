<?php $off = !empty($optional) && ($doctorRetry['input']['with_login'] ?? null) !== '1'; ?>
<div class="staff-identity-grid" data-login-fields <?= $off ? 'hidden' : '' ?>>
    <?php foreach (['email'=>'email', 'password'=>'password', 'password_confirm'=>'confirmPassword'] as $field=>$label): ?>
        <div class="form-field">
            <label for="doctor-<?= $field ?>"><?= esc(lang('UserRole.'.$label)) ?></label>
            <input id="doctor-<?= $field ?>" name="<?= $field ?>" dir="ltr" <?= $off ? 'disabled' : '' ?> required
                <?php if (isset($doctorRetry['errors'][$field])): ?>aria-invalid="true"
                    <?= empty($optional) ? 'aria-describedby="doctor-error-'.$field.'"' : '' ?>
                <?php endif ?>
                <?php if ($field === 'email'): ?>
                    type="email" maxlength="254" autocomplete="off" value="<?= esc(!empty($optional) ? ($doctorRetry['input']['email'] ?? '') : old('email','',false), 'attr') ?>"
                <?php else: ?>
                    type="password" minlength="8" maxlength="255" autocomplete="new-password"
                <?php endif ?>>
        </div>
    <?php endforeach ?>
</div>
