<?php if (array_filter($duties)): ?>
    <small class="form-help" role="status" data-role-duties="<?= esc(json_encode($duties, JSON_THROW_ON_ERROR), 'attr') ?>"><?= esc($duties[is_scalar($selected) ? $selected : ''] ?? '') ?></small>
<?php endif ?>
